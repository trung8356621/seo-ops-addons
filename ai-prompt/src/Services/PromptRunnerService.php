<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services;

use App\Models\ApiConnection;
use Omnichannel\Addons\AiPrompt\DataTransfer\AiRoutingContext;
use Omnichannel\Addons\AiPrompt\DataTransfer\RoutedAiCandidate;
use Omnichannel\Addons\AiPrompt\Exceptions\AiRouteCapabilitySkipException;
use Omnichannel\Addons\AiPrompt\Exceptions\AiRoutesExhaustedException;
use Omnichannel\Addons\AiPrompt\Exceptions\AiRoutingException;
use Omnichannel\Addons\AiPrompt\Exceptions\PromptBudgetException;
use Omnichannel\Addons\AiPrompt\Exceptions\PromptRunException;
use Omnichannel\Addons\AiPrompt\Extension\Resolvers\AiProviderResolver;
use Omnichannel\Addons\AiPrompt\Models\PromptResult;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\Models\SeoPromptPart;
use Omnichannel\Addons\AiPrompt\PromptBudget\HtmlSafeRewriteSplitStrategy;
use Omnichannel\Addons\AiPrompt\PromptBudget\KeywordDiscoveryBudgetStrategy;
use Omnichannel\Addons\AiPrompt\PromptBudget\LongFormArticleSplitStrategy;
use Omnichannel\Addons\AiPrompt\PromptBudget\PromptChunkLedger;
use Omnichannel\Addons\AiPrompt\PromptHooks\Exceptions\InvalidOutput;
use Omnichannel\Addons\AiPrompt\PromptHooks\Exceptions\OutputTruncated;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeArticleGenerator;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeBreadcrumbBag;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeExecutionGuard;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreePromptIsolationGuard;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeRunState;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeSectionUnit;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeSectionValidator;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeTrackedProviderCall;
use Omnichannel\Addons\AiPrompt\Services\Ai\DeepSeekChatClient;
use Omnichannel\Addons\AiPrompt\Services\Ai\GeminiGenerateContentClient;
use Omnichannel\Addons\AiPrompt\Support\AiCostPolicyScope;
use Omnichannel\Addons\AiPrompt\Support\AiExecutionModelAttribution;
use Omnichannel\Addons\AiPrompt\Support\AiExecutionProfile;
use Omnichannel\Addons\AiPrompt\Support\AiFailureClass;
use Omnichannel\Addons\AiPrompt\Support\ApiConnectionProviders;
use Omnichannel\Addons\AiPrompt\Support\ArticleContentGenerationHooks;
use Omnichannel\Addons\AiPrompt\Support\ArticleGenerationShape;
use Omnichannel\Addons\AiPrompt\Support\ArticleGenerationStrategy;
use Omnichannel\Addons\AiPrompt\Support\ArticleGenerationStrategySnapshot;
use Omnichannel\Addons\AiPrompt\Support\PromptPostProcessing;
use Omnichannel\Addons\AiPrompt\Support\CompiledPromptInstructions;
use Omnichannel\Addons\AiPrompt\Support\ShortPromptHookExecutionBounds;
use Omnichannel\Addons\AiPrompt\Support\MetaDescriptionOutputGuard;
use Omnichannel\Addons\AiPrompt\Support\AiExecutionTransport;
use Omnichannel\Addons\Content\Services\GeneratedContentQualityValidator;
use Omnichannel\Addons\Content\DataTransfer\GeneratedContentQualityResult;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageIssueFeatureFlags;
use Omnichannel\Addons\Content\Support\ArticleGenerationLengthValidator;
use Omnichannel\Addons\Content\Support\ArticleLanguageCode;
use Omnichannel\Addons\Content\Support\Utf8Sanitizer;
use Omnichannel\Addons\Media\Services\MediaGenerationService;
use Omnichannel\Addons\Media\Support\ImageToolType;
use RuntimeException;

class PromptRunnerService
{
    private const FAQ_STRUCTURED_OUTPUT_CONTRACT_MARKER = 'FAQ_JSON_OUTPUT_CONTRACT_V1';

    public function __construct(
        private readonly AiExecutionService $aiExecution,
        private readonly MediaGenerationService $mediaGeneration,
        private readonly PromptMediaStorageService $promptMediaStorage,
        private readonly AiModelRouterService $aiModelRouter,
        private readonly AiModelsReadinessService $aiModelsReadiness,
        private readonly AiProviderResolver $aiProviderResolver,
        private readonly GeminiGenerateContentClient $geminiClient,
        private readonly PromptExecutionProfileResolver $profileResolver,
        private readonly DeepSeekChatClient $deepSeekClient,
        private readonly ?PromptBudgetPreflightService $budgetPreflight = null,
        private readonly ?SeoPromptPartsCompiler $partsCompiler = null,
    ) {}

    private function budgetPreflight(): PromptBudgetPreflightService
    {
        if ($this->budgetPreflight instanceof PromptBudgetPreflightService) {
            return $this->budgetPreflight;
        }

        return function_exists('app') && app()->bound(PromptBudgetPreflightService::class)
            ? app(PromptBudgetPreflightService::class)
            : new PromptBudgetPreflightService;
    }

    private function articleExecutionPlanner(): ArticleGenerationExecutionPlanner
    {
        return function_exists('app') && app()->bound(ArticleGenerationExecutionPlanner::class)
            ? app(ArticleGenerationExecutionPlanner::class)
            : new ArticleGenerationExecutionPlanner($this->aiModelRouter);
    }

    private function partsCompiler(): SeoPromptPartsCompiler
    {
        if ($this->partsCompiler instanceof SeoPromptPartsCompiler) {
            return $this->partsCompiler;
        }

        return function_exists('app') && app()->bound(SeoPromptPartsCompiler::class)
            ? app(SeoPromptPartsCompiler::class)
            : new SeoPromptPartsCompiler;
    }

    /**
     * @param  array<string, mixed>  $variables  Prompt scalars + nested side-channels (quick_split, product_gallery, …)
     * @param  bool  $runFullDependentChain  false = chỉ chạy task cha (dùng khi test từng bước)
     * @param  int|null  $onlySubTaskIndex  Chỉ chạy một sub_task (0-based); cần PARENT_RESULT trong $variables
     */
    public function run(
        SeoPrompt $prompt,
        array $variables,
        ?string $modelOverride = null,
        bool $isTaskMode = true,
        bool $runFullDependentChain = true,
        ?int $onlySubTaskIndex = null,
        ?int $reuseResultId = null,
    ): PromptResult {
        $prompt->loadMissing(['aiConnection']);

        $variables = Utf8Sanitizer::variablesForAi($variables);
        $variables = app(PromptLanguageVariableService::class)->mergeInto($variables);

        $connection = $prompt->aiConnection;
        $toolType = $this->normalizeToolType($prompt);
        $imageTool = ImageToolType::fromMixed($toolType);
        $profile = $this->profileResolver->resolve($prompt, (string) ($prompt->hook_key ?? ''), $toolType);
        $hookKeyEarly = trim((string) ($prompt->hook_key ?? ''));

        $routingContext = $this->routingContextForPrompt($prompt, $connection, $imageTool->isImagePipeline(), $variables);

        // Article: resolve first usable AI Center route BEFORE compile; shape from route cost_class.
        if (ArticleContentGenerationHooks::matches($hookKeyEarly)) {
            [$primary, $shapeSnapshot, $variables] = $this->articleExecutionPlanner()
                ->plan($profile->value, $routingContext, $variables);
            $connection = $primary->connection;
            $routingContext = $this->routingContextForPrompt(
                $prompt,
                $connection,
                $imageTool->isImagePipeline(),
                $variables,
            );

            if ($shapeSnapshot->generationShape->isSectioned()) {
                return $this->runSectionedFreeAsPromptResult($prompt, $variables, $isTaskMode, $reuseResultId);
            }
        }

        $candidate = $this->aiModelRouter->resolve($profile->value, $routingContext);
        $connection = $candidate->connection;

        if ($imageTool->isImagePipeline() && $connection->provider !== 'gemini') {
            throw new PromptRunException(
                'Prompt công cụ Hình ảnh yêu cầu kết nối Gemini (Imagen / Nano Banana), không dùng Claude/DeepSeek.',
            );
        }

        $category = filled($modelOverride) && \Omnichannel\Addons\Seo\Support\AiModelCategory::isValid($modelOverride)
            ? $modelOverride
            : $this->aiModelRouter->resolveCategoryForPrompt($prompt, $toolType);

        // Test chuỗi prompt ảnh: cho phép chạy trực tiếp pipeline ảnh ngay từ nút "Chạy prompt cha".
        // Mục tiêu: ép kết quả bước 1 phải là URL ảnh để người dùng xác nhận render trước khi chạy sub_task.
        if (
            $imageTool->isImagePipeline()
            && $onlySubTaskIndex === null
            && ! $runFullDependentChain
            && $this->hasDependentSubTasks($prompt)
        ) {
            return $this->runDirectImagePreview(
                $prompt,
                $variables,
                $connection,
                $category,
                $isTaskMode,
            );
        }

        if ($this->hasDependentSubTasks($prompt)) {
            if ($onlySubTaskIndex !== null) {
                return $this->runDependentSubTaskStepOnly(
                    $prompt,
                    $variables,
                    $connection,
                    $category,
                    $isTaskMode,
                    $onlySubTaskIndex,
                );
            }

            if (! $runFullDependentChain) {
                return $this->runDependentParentStepOnly(
                    $prompt,
                    $variables,
                    $connection,
                    $category,
                    $isTaskMode,
                );
            }

            return $this->runDependentSubTaskChain(
                $prompt,
                $variables,
                $connection,
                $category,
                $isTaskMode,
            );
        }

        $compiled = $this->compilePrompt($prompt, $variables);
        $variables = $this->stampCompiledChatVariables($prompt, $variables, $compiled);

        if ($reuseResultId !== null && $reuseResultId > 0) {
            $result = PromptResult::query()->find($reuseResultId);
            if (! $result instanceof PromptResult) {
                throw new PromptRunException('Không tìm thấy bản ghi Prompt History để tiếp tục chạy.');
            }

            $result->update([
                'prompt_id' => $prompt->id,
                'status' => 'running',
                'input_snapshot' => $this->sanitizeInputSnapshot(array_merge(
                    $this->strategySnapshotFields($variables),
                    $this->withIntendedImageModels(
                        $this->withImageOutputModeAudit([
                            'variables' => $variables,
                            'compiled_prompt' => $compiled,
                            'model_category' => $category,
                            'is_task_mode' => $isTaskMode,
                            'tools' => $toolType,
                        ], $prompt, $variables, $toolType),
                        $prompt,
                        $compiled,
                        $variables,
                        $toolType,
                    ),
                )),
                'output_text' => null,
                'error_message' => null,
                'started_at' => now(),
                'finished_at' => null,
            ]);
        } else {
            $result = PromptResult::query()->create([
                'prompt_id' => $prompt->id,
                'user_id' => (int) auth()->id(),
                'site_id' => 0,
                'status' => 'running',
                'input_snapshot' => $this->sanitizeInputSnapshot(array_merge(
                    $this->strategySnapshotFields($variables),
                    $this->withIntendedImageModels(
                        $this->withImageOutputModeAudit([
                            'variables' => $variables,
                            'compiled_prompt' => $compiled,
                            'model_category' => $category,
                            'is_task_mode' => $isTaskMode,
                            'tools' => $toolType,
                        ], $prompt, $variables, $toolType),
                        $prompt,
                        $compiled,
                        $variables,
                        $toolType,
                    ),
                )),
                'started_at' => now(),
            ]);
        }

        try {
            [$output, $usage, $rawModel, $mediaMeta] = array_pad($this->executeWithModelRouting(
                $connection,
                $prompt,
                $compiled,
                $variables,
                $isTaskMode,
                $toolType,
                $category,
            ), 4, []);
            $output = $this->promptMediaStorage->persistRemoteMediaIfPresent($output, $toolType, $rawModel);
            $output = $this->enforceMediaOnlyOutput($output, $toolType);

            $result->update([
                'status' => 'completed',
                'output_text' => $output,
                'token_usage' => is_array($usage) ? $this->sanitizeTokenUsage($usage) : $usage,
                'finished_at' => now(),
                'input_snapshot' => $this->sanitizeInputSnapshot(array_merge(
                    is_array($result->input_snapshot) ? $result->input_snapshot : [],
                    $this->strategySnapshotFields($variables),
                    ImageToolType::fromMixed($toolType)->isImagePipeline()
                        ? $this->imagePipelineSnapshotFields($toolType, $rawModel, is_array($mediaMeta) ? $mediaMeta : [])
                        : $this->executionModelAttributionFields(
                            $toolType,
                            is_string($rawModel) ? $rawModel : null,
                            is_array($usage) ? $usage : null,
                            requestedModel: $this->resolveRequestedModelLabel($variables, $category),
                        ),
                )),
            ]);
        } catch (\Throwable $exception) {
            $this->markPromptResultFailed($result, $exception);

            throw $this->rethrowWithPromptResultId($exception, (int) $result->id);
        }

        return $result->fresh();
    }

    /**
     * Prompt tools=image + có sub_task + mode test từng bước:
     * bước đầu chạy trực tiếp Imagen/Nano Banana và bắt buộc trả URL ảnh.
     *
     * @param  array<string, string>  $variables
     */
    private function runDirectImagePreview(
        SeoPrompt $prompt,
        array $variables,
        ApiConnection $connection,
        string $category,
        bool $isTaskMode,
    ): PromptResult {
        $compiled = $this->compilePrompt($prompt, $variables);

        $result = PromptResult::query()->create([
            'prompt_id' => $prompt->id,
            'user_id' => (int) auth()->id(),
            'site_id' => 0,
            'status' => 'running',
            'input_snapshot' => $this->sanitizeInputSnapshot($this->withIntendedImageModels(
                $this->withImageOutputModeAudit([
                    'variables' => $variables,
                    'compiled_prompt' => $compiled,
                    'model_category' => $category,
                    'is_task_mode' => $isTaskMode,
                    'tools' => $this->normalizeToolType($prompt),
                    'chain_mode' => true,
                    'chain_step' => 'task',
                    'chain_step_index' => 0,
                    'direct_image_preview' => true,
                ], $prompt, $variables, $this->normalizeToolType($prompt)),
                $prompt,
                $compiled,
                $variables,
                $this->normalizeToolType($prompt),
            )),
            'started_at' => now(),
        ]);

        try {
            $media = $this->mediaGeneration->executeImage(
                $connection,
                $prompt,
                $compiled,
                $variables,
            );
            $output = $media['url'];
            $usage = $media['usage'];
            $renderModel = $media['model_used'];

            $output = $this->promptMediaStorage->persistRemoteMediaIfPresent($output, 'image', $renderModel);
            $output = $this->enforceMediaOnlyOutput($output, 'image');

            $result->update([
                'status' => 'completed',
                'output_text' => $output,
                'token_usage' => is_array($usage) ? $this->sanitizeTokenUsage($usage) : $usage,
                'finished_at' => now(),
                'input_snapshot' => $this->sanitizeInputSnapshot(array_merge(
                    is_array($result->input_snapshot) ? $result->input_snapshot : [],
                    $this->imagePipelineSnapshotFields($this->normalizeToolType($prompt), $renderModel, $media),
                )),
            ]);
        } catch (\Throwable $exception) {
            $this->markPromptResultFailed($result, $exception);

            throw $this->rethrowWithPromptResultId($exception, (int) $result->id);
        }

        return $result->fresh();
    }

    /**
     * Chạy thử với prompt đã ghép/sửa tay (trang test — không compile lại từ biến form).
     *
     * @param  array<string, string>  $variables
     */
    public function runWithCompiledPrompt(
        SeoPrompt $prompt,
        string $compiled,
        array $variables = [],
        bool $isTaskMode = true,
        bool $chainParentStep = false,
    ): PromptResult {
        $prompt->loadMissing(['aiConnection']);

        $compiled = Utf8Sanitizer::string(trim($compiled));
        if ($compiled === '') {
            throw new PromptRunException('Prompt trống — nhập nội dung trước khi chạy thử.');
        }

        $variables = Utf8Sanitizer::variablesForAi($variables);
        $variables = app(PromptLanguageVariableService::class)->mergeInto($variables);
        if (! isset($variables['_compiled_user'])) {
            $variables['_compiled_system'] = (string) ($variables['_compiled_system'] ?? '');
            $variables['_compiled_user'] = $compiled;
        }

        $connection = $prompt->aiConnection;
        $toolType = $this->normalizeToolType($prompt);
        $profile = $this->profileResolver->resolve($prompt, (string) ($prompt->hook_key ?? ''), $toolType);
        $hookKeyEarly = trim((string) ($prompt->hook_key ?? ''));
        $routingContext = $this->routingContextForPrompt(
            $prompt,
            $connection,
            ImageToolType::fromMixed($toolType)->isImagePipeline(),
            $variables,
        );

        if (ArticleContentGenerationHooks::matches($hookKeyEarly)) {
            [$primary, $shapeSnapshot, $variables] = $this->articleExecutionPlanner()
                ->plan($profile->value, $routingContext, $variables);
            $connection = $primary->connection;
            $routingContext = $this->routingContextForPrompt(
                $prompt,
                $connection,
                ImageToolType::fromMixed($toolType)->isImagePipeline(),
                $variables,
            );

            if ($shapeSnapshot->generationShape->isSectioned()) {
                // Ignore precompiled whole-article prompt — sectioned owns provider prompts.
                return $this->runSectionedFreeAsPromptResult($prompt, $variables, $isTaskMode, null);
            }
        }

        $candidate = $this->aiModelRouter->resolve($profile->value, $routingContext);
        $connection = $candidate->connection;

        if (ImageToolType::fromMixed($toolType)->isImagePipeline() && $connection->provider !== 'gemini') {
            throw new PromptRunException(
                'Prompt công cụ Hình ảnh yêu cầu kết nối Gemini (Imagen / Nano Banana), không dùng Claude.',
            );
        }

        $category = $this->aiModelRouter->resolveCategoryForPrompt($prompt, $toolType);

        $snapshot = $this->withIntendedImageModels(
            $this->withImageOutputModeAudit([
                'variables' => $variables,
                'compiled_prompt' => $compiled,
                'model_category' => $category,
                'is_task_mode' => $isTaskMode,
                'tools' => $toolType,
                'manual_compiled' => true,
            ], $prompt, $variables, $toolType),
            $prompt,
            $compiled,
            $variables,
            $toolType,
        );
        $snapshot = array_merge($this->strategySnapshotFields($variables), $snapshot);

        if ($chainParentStep && $this->hasDependentSubTasks($prompt)) {
            $snapshot['chain_mode'] = true;
            $snapshot['chain_step'] = 'task';
            $snapshot['chain_step_index'] = 0;
        }

        $result = PromptResult::query()->create([
            'prompt_id' => $prompt->id,
            'user_id' => (int) auth()->id(),
            'site_id' => 0,
            'status' => 'running',
            'input_snapshot' => $this->sanitizeInputSnapshot($snapshot),
            'started_at' => now(),
        ]);

        try {
            [$output, $usage, $rawModel, $mediaMeta] = array_pad($this->executeWithModelRouting(
                $connection,
                $prompt,
                $compiled,
                $variables,
                $isTaskMode,
                $toolType,
                $category,
            ), 4, []);
            $output = $this->promptMediaStorage->persistRemoteMediaIfPresent($output, $toolType, $rawModel);
            $output = $this->enforceMediaOnlyOutput($output, $toolType);

            $result->update([
                'status' => 'completed',
                'output_text' => $output,
                'token_usage' => is_array($usage) ? $this->sanitizeTokenUsage($usage) : $usage,
                'finished_at' => now(),
                'input_snapshot' => $this->sanitizeInputSnapshot(array_merge(
                    is_array($result->input_snapshot) ? $result->input_snapshot : [],
                    $this->strategySnapshotFields($variables),
                    ImageToolType::fromMixed($toolType)->isImagePipeline()
                        ? $this->imagePipelineSnapshotFields($toolType, $rawModel, is_array($mediaMeta) ? $mediaMeta : [])
                        : $this->executionModelAttributionFields(
                            $toolType,
                            is_string($rawModel) ? $rawModel : null,
                            is_array($usage) ? $usage : null,
                            requestedModel: $this->resolveRequestedModelLabel($variables, $category),
                        ),
                )),
            ]);
        } catch (\Throwable $exception) {
            $this->markPromptResultFailed($result, $exception);

            throw $this->rethrowWithPromptResultId($exception, (int) $result->id);
        }

        return $result->fresh();
    }

    /**
     * @param  array<string, string>  $variables
     * @return array{0: string, 1: array<string, mixed>|null, 2: string, 3?: array<string, mixed>}
     */
    private function executeWithModelRouting(
        ApiConnection $connection,
        SeoPrompt $prompt,
        string $compiled,
        array $variables,
        bool $isTaskMode,
        string $toolType,
        string $category,
    ): array {
        unset($category);
        $profile = $this->profileResolver->resolve($prompt, (string) ($prompt->hook_key ?? ''), $toolType);
        $context = $this->routingContextForPrompt(
            $prompt,
            $connection,
            ImageToolType::fromMixed($toolType)->isImagePipeline(),
            $variables,
        );

        if (ImageToolType::fromMixed($toolType)->isImagePipeline()) {
            $candidates = $this->aiModelRouter->resolveAll($profile->value, $context);
            $gemini = null;
            foreach ($candidates as $candidate) {
                if ($candidate->provider !== ApiConnectionProviders::GEMINI) {
                    continue;
                }
                $gemini = $candidate;
                break;
            }
            if ($gemini === null) {
                throw AiRoutingException::noCandidate($profile->value, 'image.generate');
            }

            // Connection from AiModelRouter; raw image models from ImageRoutingStrategy
            // (omnichannel-backend). Do not pass text/profile slugs as modelsOverride.
            $media = $this->mediaGeneration->executeImage(
                $gemini->connection,
                $prompt,
                $compiled,
                $variables,
            );
            $media['routing'] = $gemini->toLogContext();

            return [
                $media['url'],
                $media['usage'] ?? null,
                (string) ($media['model_used'] ?? ''),
                $media,
            ];
        }

        $generationStrategy = ArticleGenerationStrategy::resolve(
            $variables['generation_shape'] ?? $variables['generation_strategy'] ?? null,
        );
        $hookKey = $this->effectiveHookKey($prompt, $variables);
        if (
            $generationStrategy->isSectioned()
            && ArticleContentGenerationHooks::matches($hookKey)
        ) {
            return $this->executeSectionedFreeGeneration(
                $connection,
                $prompt,
                $variables,
                $isTaskMode,
                $toolType,
                $profile,
                $context,
            );
        }

        [$output, $usage, $candidate, $fallbackCount, $reasons, $routingAttempts] = $this->aiModelRouter->executeWithProfile(
            $profile->value,
            $context,
            function (RoutedAiCandidate $routed) use ($prompt, $compiled, $variables, $isTaskMode, $toolType): array {
                return $this->executePlannedRouteAttempt(
                    $routed,
                    $prompt,
                    $compiled,
                    $variables,
                    $isTaskMode,
                    $toolType,
                );
            },
        );

        $usage = is_array($usage) ? $usage : [];
        $routingPlan = $usage['_routing_plan'] ?? null;
        $routingMode = $usage['_routing_mode'] ?? null;
        $routingDecisionSource = $usage['_routing_decision_source'] ?? null;
        $correlationId = $usage['_correlation_id'] ?? null;
        unset($usage['_routing_plan'], $usage['_routing_mode'], $usage['_routing_decision_source'], $usage['_correlation_id']);

        $usage['routing'] = array_merge($candidate->toLogContext(), [
            'fallback_count' => $fallbackCount,
            'fallback_reasons' => $reasons,
            'routing_attempts' => $routingAttempts ?? [],
            'routing_plan' => is_array($routingPlan) ? $routingPlan : null,
            'routing_mode' => is_string($routingMode) ? $routingMode : null,
            'routing_decision_source' => is_string($routingDecisionSource) ? $routingDecisionSource : null,
            'correlation_id' => is_string($correlationId) ? $correlationId : null,
            'cost_policy' => (AiCostPolicyScope::current())->value,
            'attempt' => $fallbackCount + 1,
            'attempt_number' => $fallbackCount + 1,
            'route_revision' => function_exists('app')
                ? app(CanonicalAiRouteResolver::class)->routeRevision(
                    (int) ($context->userId ?? 0) > 0
                        ? (int) $context->userId
                        : app(AiRoutingOwnerResolver::class)->resolve(
                            explicitUserId: null,
                            prompt: $prompt,
                            connection: $candidate->connection ?? $connection,
                        ),
                    $profile,
                )
                : null,
        ]);

        return [$output, $usage, $candidate->model];
    }

    public function hasDependentSubTasks(SeoPrompt $prompt): bool
    {
        return $this->getDependentSubTaskParts($prompt)->isNotEmpty();
    }

    /**
     * @return \Illuminate\Support\Collection<int, SeoPromptPart>
     */
    public function getDependentSubTaskParts(SeoPrompt $prompt): \Illuminate\Support\Collection
    {
        return $this->promptParts($prompt)
            ->where('role', 'sub_task')
            ->filter(static fn (SeoPromptPart $part): bool => trim((string) $part->content) !== '')
            ->values();
    }

    /**
     * Chỉ chạy khối task cha (test từng bước).
     *
     * @param  array<string, string>  $variables
     */
    private function runDependentParentStepOnly(
        SeoPrompt $prompt,
        array $variables,
        ApiConnection $connection,
        string $baseCategory,
        bool $isTaskMode,
    ): PromptResult {
        $parts = $this->promptParts($prompt);
        $mainTask = $parts->firstWhere('role', 'task');

        if ($mainTask === null || trim((string) $mainTask->content) === '') {
            throw new PromptRunException("Prompt thiếu khối 'Nhiệm vụ chính' (task).");
        }

        $toolType = $this->normalizeToolType($prompt);

        $result = PromptResult::query()->create([
            'prompt_id' => $prompt->id,
            'user_id' => (int) auth()->id(),
            'site_id' => 0,
            'status' => 'running',
            'input_snapshot' => $this->sanitizeInputSnapshot([
                'variables' => $variables,
                'compiled_prompt' => $this->compileChainStep($prompt, $mainTask, $variables),
                'model_category' => $baseCategory,
                'is_task_mode' => $isTaskMode,
                'tools' => $toolType,
                'chain_mode' => true,
                'chain_step' => 'task',
                'chain_step_index' => 0,
            ]),
            'started_at' => now(),
        ]);

        try {
            [$output, $usage, $rawModel, $mediaMeta] = array_pad($this->executeChainStepWithRouting(
                $connection,
                $prompt,
                $mainTask,
                $variables,
                $baseCategory,
                $isTaskMode,
                $toolType,
            ), 4, []);

            $result->update([
                'status' => 'completed',
                'output_text' => $output,
                'token_usage' => is_array($usage) ? $this->sanitizeTokenUsage($usage) : $usage,
                'finished_at' => now(),
                'input_snapshot' => $this->sanitizeInputSnapshot(array_merge(
                    is_array($result->input_snapshot) ? $result->input_snapshot : [],
                    $this->imagePipelineSnapshotFields($toolType, $rawModel, is_array($mediaMeta) ? $mediaMeta : []),
                )),
            ]);
        } catch (\Throwable $exception) {
            $this->markPromptResultFailed($result, $exception);

            throw $this->rethrowWithPromptResultId($exception, (int) $result->id);
        }

        return $result->fresh();
    }

    /**
     * Chỉ chạy một sub_task trong chuỗi (test từng bước; PARENT_RESULT = kết quả bước trước).
     *
     * @param  array<string, string>  $variables
     */
    private function runDependentSubTaskStepOnly(
        SeoPrompt $prompt,
        array $variables,
        ApiConnection $connection,
        string $baseCategory,
        bool $isTaskMode,
        int $subTaskIndex,
    ): PromptResult {
        $subTasks = $this->getDependentSubTaskParts($prompt);

        if ($subTaskIndex < 0 || $subTaskIndex >= $subTasks->count()) {
            throw new PromptRunException('Không tìm thấy prompt con #'.($subTaskIndex + 1).' trong chuỗi.');
        }

        if (trim((string) ($variables['PARENT_RESULT'] ?? '')) === '') {
            throw new PromptRunException('Thiếu {{PARENT_RESULT}} — chạy prompt cha (hoặc bước con trước) trước.');
        }

        /** @var SeoPromptPart $subTask */
        $subTask = $subTasks->get($subTaskIndex);
        $toolType = $this->normalizeToolType($prompt);
        $stepName = filled($subTask->name) ? (string) $subTask->name : ('Prompt con '.($subTaskIndex + 1));

        $result = PromptResult::query()->create([
            'prompt_id' => $prompt->id,
            'user_id' => (int) auth()->id(),
            'site_id' => 0,
            'status' => 'running',
            'input_snapshot' => $this->sanitizeInputSnapshot([
                'variables' => $variables,
                'compiled_prompt' => $this->compileChainStep($prompt, $subTask, $variables),
                'model_category' => $baseCategory,
                'is_task_mode' => $isTaskMode,
                'tools' => $toolType,
                'chain_mode' => true,
                'chain_step' => 'sub_task',
                'chain_step_index' => $subTaskIndex + 1,
                'chain_step_name' => $stepName,
            ]),
            'started_at' => now(),
        ]);

        try {
            [$output, $usage, $rawModel, $mediaMeta] = array_pad($this->executeChainStepWithRouting(
                $connection,
                $prompt,
                $subTask,
                $variables,
                $baseCategory,
                $isTaskMode,
                $toolType,
            ), 4, []);

            $result->update([
                'status' => 'completed',
                'output_text' => $output,
                'token_usage' => is_array($usage) ? $this->sanitizeTokenUsage($usage) : $usage,
                'finished_at' => now(),
                'input_snapshot' => $this->sanitizeInputSnapshot(array_merge(
                    is_array($result->input_snapshot) ? $result->input_snapshot : [],
                    $this->imagePipelineSnapshotFields($toolType, $rawModel, is_array($mediaMeta) ? $mediaMeta : []),
                )),
            ]);
        } catch (\Throwable $exception) {
            $this->markPromptResultFailed($result, $exception);

            throw $this->rethrowWithPromptResultId($exception, (int) $result->id);
        }

        return $result->fresh();
    }

    /**
     * Chuỗi task → sub_task: mỗi bước cập nhật {{PARENT_RESULT}}; image/video lưu thư viện nội bộ.
     *
     * @param  array<string, string>  $variables
     */
    private function runDependentSubTaskChain(
        SeoPrompt $prompt,
        array $variables,
        ApiConnection $connection,
        string $baseCategory,
        bool $isTaskMode,
    ): PromptResult {
        $parts = $this->promptParts($prompt);
        $mainTask = $parts->firstWhere('role', 'task');
        $subTasks = $parts->where('role', 'sub_task')->values();

        if ($mainTask === null || trim((string) $mainTask->content) === '') {
            throw new PromptRunException("Prompt thiếu khối 'Nhiệm vụ chính' (task).");
        }

        $toolType = $this->normalizeToolType($prompt);
        $chainVariables = $variables;

        $result = PromptResult::query()->create([
            'prompt_id' => $prompt->id,
            'user_id' => (int) auth()->id(),
            'site_id' => 0,
            'status' => 'running',
            'input_snapshot' => $this->sanitizeInputSnapshot($this->withImageOutputModeAudit([
                'variables' => $variables,
                'compiled_prompt' => $this->compilePrompt($prompt, $variables),
                'model_category' => $baseCategory,
                'is_task_mode' => $isTaskMode,
                'tools' => $toolType,
                'chain_mode' => true,
            ], $prompt, $variables, $toolType)),
            'started_at' => now(),
        ]);

        $usageAggregate = null;
        $chainSteps = [];

        try {
            [$parentOutput, $usage] = $this->executeChainStep(
                $connection,
                $prompt,
                $mainTask,
                $chainVariables,
                $baseCategory,
                $isTaskMode,
                $toolType,
            );
            $usageAggregate = $usage;
            $chainVariables['PARENT_RESULT'] = $parentOutput;
            $chainSteps[] = [
                'role' => 'task',
                'name' => filled($mainTask->name) ? (string) $mainTask->name : 'Nhiệm vụ chính',
                'value' => $parentOutput,
            ];

            $finalOutput = $parentOutput;

            foreach ($subTasks as $subTask) {
                if (trim((string) $subTask->content) === '') {
                    continue;
                }

                [$subOutput, $subUsage] = $this->executeChainStep(
                    $connection,
                    $prompt,
                    $subTask,
                    $chainVariables,
                    $baseCategory,
                    $isTaskMode,
                    $toolType,
                );
                $usageAggregate = $this->mergeUsage($usageAggregate, $subUsage);
                $chainVariables['PARENT_RESULT'] = $subOutput;
                $finalOutput = $subOutput;
                $chainSteps[] = [
                    'role' => 'sub_task',
                    'name' => filled($subTask->name) ? (string) $subTask->name : 'Nhiệm vụ phụ thuộc',
                    'value' => $subOutput,
                ];
            }

            $result->update([
                'status' => 'completed',
                'output_text' => $finalOutput,
                'token_usage' => is_array($usageAggregate) ? $this->sanitizeTokenUsage($usageAggregate) : $usageAggregate,
                'finished_at' => now(),
                'input_snapshot' => $this->sanitizeInputSnapshot(array_merge(
                    is_array($result->input_snapshot) ? $result->input_snapshot : [],
                    [
                        'variables' => $chainVariables,
                        'chain_steps' => $chainSteps,
                    ],
                )),
            ]);
        } catch (\Throwable $exception) {
            $this->markPromptResultFailed($result, $exception);

            throw $this->rethrowWithPromptResultId($exception, (int) $result->id);
        }

        return $result->fresh();
    }

    /**
     * Một bước trong chuỗi task/sub_task (dùng cho ImageGenerationChainService).
     *
     * @param  array<string, string>  $variables
     */
    public function runChainStepOutput(
        SeoPrompt $prompt,
        SeoPromptPart $stepPart,
        array $variables,
        ?string $categoryOverride = null,
        bool $isTaskMode = true,
    ): string {
        $variables = Utf8Sanitizer::variablesForAi($variables);

        $prompt->loadMissing(['aiConnection']);
        $connection = $prompt->aiConnection;
        if ($connection === null) {
            throw new PromptRunException('Prompt chưa được gắn kết nối AI.');
        }

        $this->aiModelsReadiness->assertConnectionReady($connection);

        $toolType = $this->normalizeToolType($prompt);
        $category = filled($categoryOverride) && \Omnichannel\Addons\Seo\Support\AiModelCategory::isValid($categoryOverride)
            ? $categoryOverride
            : $this->aiModelRouter->resolveCategoryForPrompt($prompt, $toolType);

        [$output] = $this->executeChainStep(
            $connection,
            $prompt,
            $stepPart,
            $variables,
            $category,
            $isTaskMode,
            $toolType,
        );

        return $output;
    }

    /**
     * @param  array<string, string>  $variables
     * @return array{0: string, 1: array<string, mixed>|null}
     */
    /**
     * @param  array<string, string>  $variables
     * @return array{0: string, 1: array<string, mixed>|null}
     */
    private function executeChainStep(
        ApiConnection $connection,
        SeoPrompt $prompt,
        SeoPromptPart $stepPart,
        array $variables,
        string $baseCategory,
        bool $isTaskMode,
        string $toolType,
    ): array {
        [$output, $usage] = $this->executeChainStepWithRouting(
            $connection,
            $prompt,
            $stepPart,
            $variables,
            $baseCategory,
            $isTaskMode,
            $toolType,
        );

        return [$output, $usage];
    }

    /**
     * @param  array<string, string>  $variables
     * @return array{0: string, 1: array<string, mixed>|null, 2: string, 3?: array<string, mixed>}
     */
    private function executeChainStepWithRouting(
        ApiConnection $connection,
        SeoPrompt $prompt,
        SeoPromptPart $stepPart,
        array $variables,
        string $baseCategory,
        bool $isTaskMode,
        string $toolType,
    ): array {
        $chainInstructions = $this->partsCompiler()->compileChainStepInstructions($prompt, $stepPart, $variables);
        $stepBlock = $chainInstructions->userBlocks[0] ?? '';
        $compiled = Utf8Sanitizer::string($chainInstructions->toChainFlatString($stepBlock));
        $variables['_compiled_system'] = $chainInstructions->systemText();
        $variables['_compiled_user'] = $chainInstructions->userText() !== ''
            ? $chainInstructions->userText()
            : $compiled;
        $effectiveTool = $this->resolveStepToolType($prompt, $stepPart, $toolType);
        $stepCategory = $this->resolveStepCategory($prompt, $stepPart, $baseCategory, $effectiveTool);

        [$output, $usage, $rawModel, $mediaMeta] = array_pad($this->executeWithModelRouting(
            $connection,
            $prompt,
            $compiled,
            $variables,
            $isTaskMode,
            $effectiveTool,
            $stepCategory,
        ), 4, []);

        $output = $this->promptMediaStorage->persistRemoteMediaIfPresent($output, $effectiveTool, $rawModel);
        $output = $this->enforceMediaOnlyOutput($output, $effectiveTool);

        return [$output, $usage, $rawModel, is_array($mediaMeta) ? $mediaMeta : []];
    }

    private function resolveStepCategory(
        SeoPrompt $prompt,
        SeoPromptPart $stepPart,
        string $baseCategory,
        string $effectiveToolType,
    ): string {
        // Image steps bỏ category router; giữ IMAGEN_PRO chỉ để BC caller text path không gọi.
        if (ImageToolType::fromMixed($effectiveToolType)->isImagePipeline()) {
            return \Omnichannel\Addons\Seo\Support\AiModelCategory::IMAGEN_PRO;
        }

        if ($this->hasDependentSubTasks($prompt) && (string) $stepPart->role === 'task') {
            return \Omnichannel\Addons\Seo\Support\AiModelCategory::GEMINI_FLASH;
        }

        return $baseCategory;
    }

    /**
     * Chuỗi task/sub_task: bước task = văn bản; sub_task = sinh ảnh (Imagen / Nano Banana).
     * Công cụ «Hình ảnh» không có sub_task → toàn bộ prompt dùng pipeline ảnh.
     */
    private function resolveStepToolType(SeoPrompt $prompt, SeoPromptPart $stepPart, string $promptToolType): string
    {
        if ($promptToolType === ImageToolType::Video->value) {
            return ImageToolType::Video->value;
        }

        $promptImageTool = ImageToolType::fromMixed($promptToolType);

        if ($this->hasDependentSubTasks($prompt)) {
            if ((string) $stepPart->role === 'task') {
                return ImageToolType::Default->value;
            }

            return $promptImageTool->isTypography()
                ? ImageToolType::ImageTypography->value
                : ImageToolType::Image->value;
        }

        if ($promptImageTool->isImagePipeline()) {
            return $promptImageTool->value;
        }

        return ImageToolType::Default->value;
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function compileChainStep(SeoPrompt $prompt, SeoPromptPart $stepPart, array $variables): string
    {
        return $this->partsCompiler()->compileChainStep($prompt, $stepPart, $variables);
    }

    /**
     * Stamp structured system/user onto variables for provider adapters (Phase B).
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function stampCompiledChatVariables(SeoPrompt $prompt, array $variables, string $compiledFlat): array
    {
        if (! isset($variables['_compiled_system']) && ! isset($variables['_compiled_user'])) {
            $instructions = $this->partsCompiler()->compile($prompt, $variables);
            $system = $instructions->systemText();
            $user = $instructions->userText();
            if ($user === '' && $system !== '') {
                $user = $system;
                $system = '';
            }
            if ($user === '') {
                $user = $compiledFlat;
            }

            $variables['_compiled_system'] = $system;
            $variables['_compiled_user'] = $user;
        }

        // Reconcile with post-compile mutations (image inject / contracts / recompile).
        return \Omnichannel\Addons\AiPrompt\Support\CompiledChatVariableSync::align($variables, $compiledFlat);
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function withProviderChatOptions(array $options, array $variables, string $compiledFlat): array
    {
        $variables = \Omnichannel\Addons\AiPrompt\Support\CompiledChatVariableSync::align($variables, $compiledFlat);

        $system = trim((string) ($options['system'] ?? $variables['_compiled_system'] ?? ''));
        $user = trim((string) ($options['user'] ?? $variables['_compiled_user'] ?? ''));
        if ($user === '') {
            $user = trim($compiledFlat);
        }
        if ($system !== '') {
            $options['system'] = $system;
        } else {
            unset($options['system']);
        }
        $options['user'] = $user;

        return $options;
    }

    /**
     * @param  array<string, mixed>|null  $a
     * @param  array<string, mixed>|null  $b
     * @return array<string, mixed>|null
     */
    private function mergeUsage(?array $a, ?array $b): ?array
    {
        return $b ?? $a;
    }

    private function normalizeToolType(SeoPrompt $prompt): string
    {
        return ImageToolType::fromMixed($prompt->tools ?? 'default')->value;
    }

    /**
     * @return array{render_model?: string, planner_model?: string, raw_model_used: string}
     */
    private function modelSnapshotFields(string $toolType, string $modelUsed): array
    {
        $modelUsed = trim($modelUsed);
        if ($modelUsed === '') {
            return [];
        }

        if (ImageToolType::fromMixed($toolType)->isImagePipeline()) {
            return [
                'render_model' => $modelUsed,
                'raw_model_used' => $modelUsed,
            ];
        }

        return [
            'planner_model' => $modelUsed,
            'raw_model_used' => $modelUsed,
        ];
    }

    /**
     * Persist model provenance at provider-boundary — never collapse into a single silent "model".
     *
     * @param  array<string, mixed>|null  $usage
     * @return array<string, mixed>
     */
    private function executionModelAttributionFields(
        string $toolType,
        ?string $candidateModel,
        ?array $usage,
        ?string $requestedModel = null,
        ?bool $isFreeCandidate = null,
        ?string $provider = null,
        ?int $connectionId = null,
        ?int $attempt = null,
        ?string $status = null,
    ): array {
        $routing = is_array($usage['routing'] ?? null) ? $usage['routing'] : [];
        $candidate = trim((string) (
            $candidateModel
            ?? $routing['candidate_model']
            ?? $routing['model']
            ?? ''
        ));
        $requested = trim((string) (
            $requestedModel
            ?? $usage['requested_model']
            ?? $routing['requested_model']
            ?? ''
        ));
        $isFree = $isFreeCandidate;
        if ($isFree === null && array_key_exists('is_free', $routing)) {
            $isFree = (bool) $routing['is_free'];
        } elseif ($isFree === null && array_key_exists('is_free_candidate', $routing)) {
            $isFree = (bool) $routing['is_free_candidate'];
        }

        $attribution = AiExecutionModelAttribution::fromProviderAttempt(
            requestedModel: $requested !== '' ? $requested : null,
            candidateModel: $candidate,
            isFreeCandidate: $isFree ?? false,
            provider: $provider ?? (isset($routing['provider']) ? (string) $routing['provider'] : ''),
            connectionId: $connectionId ?? (isset($routing['connection_id']) ? (int) $routing['connection_id'] : null),
            usage: $usage,
            attempt: $attempt ?? (isset($routing['attempt']) ? (int) $routing['attempt'] : null),
            status: $status ?? (isset($routing['status']) ? (string) $routing['status'] : 'SUCCESS'),
        );

        $fields = $attribution->toSnapshotFields();
        if ($isFree === null) {
            unset($fields['is_free_candidate']);
        } else {
            $fields['is_free_candidate'] = $isFree;
        }

        $display = $attribution->displayModel();
        if ($display !== 'Unknown model') {
            $fields = array_merge($fields, $this->modelSnapshotFields($toolType, $display));
        } else {
            unset($fields['raw_model_used'], $fields['planner_model'], $fields['render_model']);
            $fields['model_source'] = AiExecutionModelAttribution::SOURCE_UNKNOWN;
        }

        if ($requested !== '') {
            $fields['requested_model'] = $requested;
        }

        return $fields;
    }

    /**
     * Writing pass-mode snapshot only. Outline/Vocabulary omit these fields so History
     * does not invent SINGLE_PASS / shape=single_pass for non-writing executions.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function strategySnapshotFields(array $variables): array
    {
        $taskId = (int) ($variables['project_task_id'] ?? $variables['task_id'] ?? 0);
        $taskIdField = $taskId > 0 ? ['task_id' => $taskId] : [];
        $hookKey = trim((string) ($variables['_hook_key'] ?? ''));
        if ($hookKey !== '') {
            $taskIdField['hook_key'] = $hookKey;
            $taskIdField['validation_contract'] = $hookKey;
        }

        if (! $this->variablesCarryWritingPassMode($variables)) {
            return $taskIdField;
        }

        $snapshot = ArticleGenerationStrategySnapshot::fromVariables($variables);

        $fields = array_merge([
            'strategy_override' => null,
            'generation_strategy_override' => null,
            'strategy_resolved' => $snapshot->strategyResolved,
            'strategy_source' => $snapshot->strategySource,
            'generation_strategy' => $snapshot->strategyResolved,
            'resolved_generation_strategy' => $snapshot->strategyResolved,
        ], $taskIdField);

        $passMode = trim((string) ($variables['pass_mode'] ?? ''));
        if ($passMode === '') {
            $passMode = $snapshot->strategyResolved === 'sectioned' || $snapshot->strategyResolved === 'sectioned_free'
                ? 'multiple_pass'
                : (string) ($variables['generation_shape'] ?? $snapshot->strategyResolved);
            if ($passMode === 'sectioned' || $passMode === 'sectioned_free') {
                $passMode = 'multiple_pass';
            }
            if ($passMode === '') {
                $passMode = 'single_pass';
            }
        }
        $fields['pass_mode'] = $passMode;
        if ($passMode === 'multiple_pass') {
            $fields['strategy_resolved'] = 'multiple_pass';
        }
        if (array_key_exists('writing_split_enabled', $variables)) {
            $fields['writing_split_enabled'] = (bool) $variables['writing_split_enabled'];
        }
        if (trim((string) ($variables['writing_scope'] ?? '')) !== '') {
            $fields['writing_scope'] = (string) $variables['writing_scope'];
        }
        if (trim((string) ($variables['generation_shape_source'] ?? '')) !== '') {
            $fields['generation_shape_source'] = (string) $variables['generation_shape_source'];
            $fields['strategy_source'] = (string) $variables['generation_shape_source'];
        }
        foreach ([
            'shape_decision_logical_model',
            'shape_decision_physical_route',
            'shape_decision_provider',
            'shape_decision_connection_id',
            'shape_decision_connection_name',
            'shape_decision_cost_class',
            'primary_is_free',
            'primary_model',
            'primary_model_id',
            'primary_connection_id',
        ] as $decisionKey) {
            if (array_key_exists($decisionKey, $variables) && $variables[$decisionKey] !== null && $variables[$decisionKey] !== '') {
                $fields[$decisionKey] = $variables[$decisionKey];
            }
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $variables
     */
    private function variablesCarryWritingPassMode(array $variables): bool
    {
        foreach ([
            'generation_shape',
            'generation_strategy',
            '_item_generation_strategy',
            'resolved_generation_strategy',
            'generation_strategy_override',
            'strategy_resolved',
        ] as $key) {
            if (trim((string) ($variables[$key] ?? '')) !== '') {
                return true;
            }
        }

        $hook = strtolower(trim((string) ($variables['hook_key'] ?? '')));

        return $hook === 'article.content.generate';
    }

    /**
     * Policy/config model label requested before routing — not the winning candidate.
     *
     * @param  array<string, mixed>  $variables
     */
    private function resolveRequestedModelLabel(array $variables, ?string $category = null): ?string
    {
        foreach ([
            'requested_model',
            '_item_requested_model',
            '_item_model_name',
            'preferred_model',
        ] as $key) {
            $value = trim((string) ($variables[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        $category = trim((string) ($category ?? ''));

        return $category !== '' ? $category : null;
    }

    /**
     * @param  array<string, mixed>  $media
     * @return array<string, mixed>
     */
    private function imagePipelineSnapshotFields(string $toolType, string $rawModel, array $media = []): array
    {
        $fields = $this->modelSnapshotFields($toolType, $rawModel);

        foreach ([
            'validation_model',
            'candidate_count',
            'winner_score',
            'validation_passed',
            'validation_warning',
            'missing_text_count',
            'mismatched_text_count',
            'typography_complexity_summary',
            'workflow_execution_mode',
        ] as $key) {
            if (array_key_exists($key, $media)) {
                $fields[$key] = $media[$key];
            }
        }

        return $fields;
    }

    /**
     * Dry compile of what a single-prompt run() actually sends to the model: compilePrompt() plus the
     * per-attempt structured output contract (FAQ_JSON_OUTPUT_CONTRACT_V1 for article.faq.generate with
     * _structured_output). No provider call, no PromptResult. Used by External Agent prompt.step_input.
     *
     * @param  array<string, string>  $variables
     */
    public function compileForExecution(SeoPrompt $prompt, array $variables): string
    {
        return $this->applyStructuredOutputPromptContract(
            $this->compilePrompt($prompt, $variables),
            $this->effectiveHookKey($prompt, $variables),
            $variables,
        );
    }

    /**
     * @param  array<string, string>  $variables
     */
    public function compilePrompt(SeoPrompt $prompt, array $variables): string
    {
        $variables = app(PromptLanguageVariableService::class)->mergeInto($variables);

        $strategy = (new \Omnichannel\Addons\AiPrompt\Support\ArticleGenerationStrategyResolver)
            ->resolve($variables);
        if ($strategy->isSectioned()) {
            throw new PromptRunException(
                'SECTIONED_NORMAL_COMPILER_INVOKED: normal article compilePrompt must not run when generation_shape=sectioned.',
                0,
                null,
                [
                    'failure_code' => 'SECTIONED_NORMAL_COMPILER_INVOKED',
                    'hook_key' => (string) ($prompt->hook_key ?? ''),
                    'prompt_id' => (int) $prompt->id,
                    'retryable' => false,
                ],
            );
        }

        $assembled = $this->compileInstructions($prompt, $variables)->toFlatString();

        if (
            strtolower(trim((string) ($prompt->hook_key ?? $variables['hook_key'] ?? ''))) === 'article.content.generate'
            && \Omnichannel\Addons\AiPrompt\Support\ArticleWritingContract::isBodyOnly($variables)
        ) {
            $assembled = \Omnichannel\Addons\AiPrompt\Support\ArticleWritingContract::applyToCompiledPrompt($assembled);
        }

        if (ImageToolType::fromMixed($prompt->tools ?? 'default')->isImagePipeline()) {
            $config = PromptPostProcessing::resolveFromVariablesOrPrompt($variables, $prompt);
            $assembled = app(ImageOutputModePromptInjector::class)->inject($assembled, $config);
        }

        return Utf8Sanitizer::string($assembled);
    }

    /**
     * Structured Prompt Parts compile (SSOT). Hook templates/contracts are applied elsewhere.
     *
     * @param  array<string, string>  $variables
     */
    public function compileInstructions(SeoPrompt $prompt, array $variables = []): CompiledPromptInstructions
    {
        $variables = app(PromptLanguageVariableService::class)->mergeInto($variables);

        $hookKey = strtolower(trim((string) ($prompt->hook_key ?? '')));
        if ($hookKey === 'article.content.generate') {
            $compileVars = $this->prepareArticleWritingCompileVariables($prompt, $variables);

            return $this->partsCompiler()->compile(
                $prompt,
                $compileVars,
                [
                    'input',
                    'article_outline',
                    'outline',
                    'article_writing_raw_input',
                    'article_vocabulary',
                    'writing_scope_instructions',
                    'section_outline',
                ],
            );
        }

        return $this->partsCompiler()->compile($prompt, $variables);
    }

    /**
     * Deduplicate overlapping outline / vocabulary / raw-input aliases for article.content.generate
     * without mutating caller variables.
     *
     * @param  array<string, string>  $variables
     * @return array<string, string>
     */
    private function prepareArticleWritingCompileVariables(SeoPrompt $prompt, array $variables): array
    {
        $input = isset($variables['input']) && is_string($variables['input']) ? $variables['input'] : '';
        $knownOutline = trim((string) ($variables['article_outline'] ?? $variables['outline'] ?? ''));
        $inputIsOutline = $input !== '' && (
            str_contains($input, '[START_TASK_1_OUTLINE]')
            || ($knownOutline !== '' && trim($input) === $knownOutline)
        );
        foreach ([
            'article_outline', 'outline', 'section_outline', 'article_writing_raw_input',
            'outline_markdown', 'direct_publish_outline_markdown', 'reused_outline_markdown',
            'original_outline', 'full_outline', 'article_outline_full',
        ] as $outlineAlias) {
            if (isset($variables[$outlineAlias]) && is_string($variables[$outlineAlias])) {
                $variables[$outlineAlias] = \Omnichannel\Addons\Content\Services\OutlineStructuredRowsNormalizer::stripTargetWordMetadata(
                    $variables[$outlineAlias],
                );
            }
        }
        if ($inputIsOutline) {
            $variables['input'] = \Omnichannel\Addons\Content\Services\OutlineStructuredRowsNormalizer::stripTargetWordMetadata($input);
        }

        $referenced = [];
        foreach ($prompt->resolvedParts() as $part) {
            $meta = is_array($part->meta ?? null) ? $part->meta : [];
            foreach ([
                (string) ($part->content ?? ''),
                (string) ($meta['rules'] ?? ''),
                (string) ($meta['specific_constraints'] ?? ''),
            ] as $text) {
                if ($text !== '' && preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', $text, $matches) > 0) {
                    foreach ($matches[1] as $key) {
                        $referenced[$key] = true;
                    }
                }
            }
        }

        $inputVal = trim((string) ($variables['input'] ?? ''));
        if (isset($referenced['input']) && $inputVal !== '') {
            // If {{input}} already carries the outline / raw source, clear secondary aliases
            // so the same Full Outline or Vocabulary is not rendered twice in Paid Single.
            $hasOutlineInInput = str_contains($inputVal, '[START_TASK_1_OUTLINE]')
                || str_contains($inputVal, 'Nội dung đầu vào:');
            if ($hasOutlineInInput) {
                foreach (['article_outline', 'outline', 'section_outline', 'article_writing_raw_input'] as $alias) {
                    if (array_key_exists($alias, $variables)) {
                        $variables[$alias] = '';
                    }
                }
            }

            if (str_contains($inputVal, '[START_TASK_2_VOCABULARY]')) {
                $variables['article_vocabulary'] = '';
            }
        } elseif (isset($referenced['article_outline']) && isset($referenced['outline'])) {
            $articleOutline = trim((string) ($variables['article_outline'] ?? ''));
            if ($articleOutline !== '') {
                $variables['outline'] = '';
            }
        }

        // Specialized Meta owns the Meta Description (stamped from the real workflow config): tell
        // Writing through {{input}}. The backend still drops the line if the model outputs it.
        if (isset($referenced['input'])) {
            $variables = \Omnichannel\Addons\AiPrompt\Support\MetaDescriptionOwnership::applyWritingInstruction($variables);
        }

        return $variables;
    }

    /**
     * Ghép các part thành prompt đầy đủ, giữ nguyên placeholder {{biến}}.
     */
    public function compileRawPrompt(SeoPrompt $prompt): string
    {
        return Utf8Sanitizer::string($this->partsCompiler()->compile($prompt, [])->toFlatString());
    }

    /**
     * @return \Illuminate\Support\Collection<int, SeoPromptPart>
     */
    private function promptParts(SeoPrompt $prompt): \Illuminate\Support\Collection
    {
        return $prompt->resolvedParts();
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function withIntendedImageModels(
        array $snapshot,
        SeoPrompt $prompt,
        string $compiled,
        array $variables,
        string $toolType,
    ): array {
        if (! ImageToolType::fromMixed($toolType)->isImagePipeline()) {
            return $snapshot;
        }

        $models = $this->mediaGeneration->intendedRenderModels($prompt, $compiled, $variables);
        $first = trim((string) ($models[0] ?? ''));
        if ($first === '') {
            return $snapshot;
        }

        $snapshot = array_merge($snapshot, $this->modelSnapshotFields($toolType, $first));
        $snapshot['render_model_pending'] = true;
        $snapshot['image_models_to_try'] = $models;

        return $snapshot;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function withImageOutputModeAudit(
        array $snapshot,
        SeoPrompt $prompt,
        array $variables,
        string $toolType,
    ): array {
        if (! ImageToolType::fromMixed($toolType)->isImagePipeline()) {
            return $snapshot;
        }

        $config = PromptPostProcessing::resolveFromVariablesOrPrompt($variables, $prompt);
        $snapshot['image_output_mode'] = app(ImageOutputModePromptInjector::class)->auditMeta($config);

        return $snapshot;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function sanitizeInputSnapshot(array $snapshot): array
    {
        $snapshot = Utf8Sanitizer::arrayDeep($snapshot);
        unset($snapshot['compiled_prompt']);

        return $this->withResolvedArticleLengthSnapshot($snapshot);
    }

    /**
     * Snapshot immutable resolved_article_length từ runtime variables — không đọc lại Settings sau này.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function withResolvedArticleLengthSnapshot(array $snapshot): array
    {
        if (array_key_exists('resolved_article_length', $snapshot)
            && is_numeric($snapshot['resolved_article_length'])
            && (int) $snapshot['resolved_article_length'] > 0
        ) {
            $snapshot['resolved_article_length'] = (int) $snapshot['resolved_article_length'];

            return $snapshot;
        }

        $variables = is_array($snapshot['variables'] ?? null) ? $snapshot['variables'] : [];
        if (! array_key_exists('article_length', $variables)
            || $variables['article_length'] === null
            || $variables['article_length'] === ''
        ) {
            return $snapshot;
        }

        $raw = $variables['article_length'];
        if (is_int($raw) || is_float($raw) || (is_string($raw) && is_numeric($raw))) {
            $resolved = (int) $raw;
        } elseif (is_string($raw) && preg_match('/(\d+)/', $raw, $matches) === 1) {
            $resolved = (int) $matches[1];
        } else {
            return $snapshot;
        }

        if ($resolved > 0) {
            $snapshot['resolved_article_length'] = $resolved;
        }

        return $snapshot;
    }

    /**
     * @param  array<string, mixed>|null  $usage
     * @return array<string, mixed>|null
     */
    private function sanitizeTokenUsage(?array $usage): ?array
    {
        return $usage === null ? null : $this->sanitizeInputSnapshot($usage);
    }

    private function sanitizeErrorMessage(string $message): string
    {
        return Utf8Sanitizer::string($message);
    }

    /**
     * Persist sectioned_free as parent PromptResult with orchestrator summary (no whole-article compile).
     *
     * @param  array<string, mixed>  $variables
     */
    private function runSectionedFreeAsPromptResult(
        SeoPrompt $prompt,
        array $variables,
        bool $isTaskMode,
        ?int $reuseResultId,
    ): PromptResult {
        unset($isTaskMode);
        $toolType = $this->normalizeToolType($prompt);
        $profile = $this->profileResolver->resolve($prompt, (string) ($prompt->hook_key ?? ''), $toolType);
        $baseContext = $this->routingContextForPrompt(
            $prompt,
            $prompt->aiConnection,
            false,
            $variables,
        );

        $summaryPrompt = "Strategy: sectioned\nParent node is an orchestrator — no whole-article provider prompt.";

        if ($reuseResultId !== null && $reuseResultId > 0) {
            $result = PromptResult::query()->find($reuseResultId);
            if (! $result instanceof PromptResult) {
                throw new PromptRunException('Không tìm thấy bản ghi Prompt History để tiếp tục chạy.');
            }
            $result->update([
                'prompt_id' => $prompt->id,
                'status' => 'running',
                'input_snapshot' => $this->sanitizeInputSnapshot([
                    'variables' => $variables,
                    'compiled_prompt' => $summaryPrompt,
                    'sectioned_free_orchestrator' => true,
                    'tools' => $toolType,
                ]),
                'output_text' => null,
                'error_message' => null,
                'started_at' => now(),
                'finished_at' => null,
            ]);
        } else {
            $result = PromptResult::query()->create([
                'prompt_id' => $prompt->id,
                'user_id' => (int) auth()->id(),
                'site_id' => 0,
                'status' => 'running',
                'input_snapshot' => $this->sanitizeInputSnapshot([
                    'variables' => $variables,
                    'compiled_prompt' => $summaryPrompt,
                    'sectioned_free_orchestrator' => true,
                    'tools' => $toolType,
                ]),
                'started_at' => now(),
            ]);
        }

        $runId = trim((string) ($variables['_execution_run_id'] ?? ''));
        if ($runId === '') {
            $runId = uniqid('sf_', true);
            $variables['_execution_run_id'] = $runId;
        }

        SectionedFreeExecutionGuard::enter([
            'run_id' => $runId,
            'parent_prompt_result_id' => (int) $result->id,
        ]);

        try {
            [$output, $usage, $rawModel] = $this->executeSectionedFreeGeneration(
                $prompt->aiConnection,
                $prompt,
                $variables,
                true,
                $toolType,
                $profile,
                $baseContext,
                (int) $result->id,
            );
            $childIds = is_array($usage['child_prompt_result_ids'] ?? null)
                ? array_values(array_map('intval', $usage['child_prompt_result_ids']))
                : [];
            $result->update([
                'status' => 'completed',
                'output_text' => $output,
                'token_usage' => is_array($usage) ? $this->sanitizeTokenUsage($usage) : $usage,
                'finished_at' => now(),
                'input_snapshot' => $this->sanitizeInputSnapshot(array_merge(
                    is_array($result->input_snapshot) ? $result->input_snapshot : [],
                    [
                        'sectioned_free_metrics' => is_array($usage['sectioned_free'] ?? null)
                            ? $usage['sectioned_free']
                            : [],
                        'sectioned_free_trace' => $usage['sectioned_free_trace'] ?? [],
                        'child_prompt_result_ids' => $childIds,
                        'breadcrumbs' => $usage['breadcrumbs'] ?? [],
                        'legacy_whole_article_calls' => 0,
                        'legacy_validator_reached' => false,
                        'compiled_prompt' => $this->formatSectionedFreeParentSummary(
                            is_array($usage) ? $usage : [],
                        ),
                    ],
                )),
            ]);
            unset($rawModel);
        } catch (\Throwable $exception) {
            $this->markPromptResultFailed($result, $exception);

            throw $this->rethrowWithPromptResultId($exception, (int) $result->id);
        } finally {
            SectionedFreeExecutionGuard::leave();
        }

        return $result->fresh();
    }

    /**
     * @param  array<string, mixed>  $usage
     */
    private function formatSectionedFreeParentSummary(array $usage): string
    {
        $metrics = is_array($usage['sectioned_free'] ?? null) ? $usage['sectioned_free'] : [];

        return implode("\n", [
            'Strategy: sectioned',
            'Generation units: '.(string) ($metrics['generation_unit_count'] ?? 0),
            'Provider calls: '.(string) ($usage['provider_calls'] ?? $metrics['total_attempts'] ?? 0),
            'Final words: '.(string) ($usage['assembled_word_count'] ?? $metrics['final_assembled_word_count'] ?? 0),
            '',
            'Parent node is an orchestrator — it does not send a whole-article provider prompt.',
        ]);
    }

    /**
     * Public section provider call for sectioned_free orchestrator (hook path).
     * Does not compile whole-article prompt and does not run whole-article quality/length gates.
     *
     * @param  array<string, mixed>  $variables
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function callProviderForSectionedFree(
        RoutedAiCandidate $routed,
        SeoPrompt $prompt,
        string $sectionPrompt,
        array $variables,
        string $toolType,
        SectionedFreeSectionUnit $unit,
    ): array {
        if (! \Omnichannel\Addons\AiPrompt\Support\AiConnectionCredential::isUsable(
            $routed->connection->api_key ?? null,
        )) {
            throw new PromptRunException(
                'NO_AI_CONNECTION: configured connection has no usable API key.',
                0,
                null,
                [
                    'failure_code' => 'NO_AI_CONNECTION',
                    'connection_id' => (int) $routed->connection->id,
                    'retryable' => false,
                    'auto_create_credential' => false,
                ],
            );
        }

        $sectionHookKey = (string) ($prompt->hook_key ?? '');
        $callOptions = array_merge($routed->options, [
            'omit_application_output_ceiling' => true,
            'hook_key' => $sectionHookKey,
            'sectioned_free_section_id' => $unit->sectionId,
            'section_id' => $unit->sectionId,
            'execution_profile' => $routed->profile,
            'execution_transport' => \Omnichannel\Addons\AiPrompt\Support\AiExecutionTransport::Background->value,
        ], \Omnichannel\Addons\AiPrompt\Support\ShortPromptHookExecutionBounds::providerOptions($sectionHookKey));

        (new SectionedFreePromptIsolationGuard)->assertSectionPromptIsIsolated($sectionPrompt, [
            'section_id' => $unit->sectionId,
            'run_id' => trim((string) ($variables['_execution_run_id'] ?? $variables['run_id'] ?? '')),
        ]);

        [$output, $usage] = $this->callProvider(
            $routed->connection,
            $prompt,
            $sectionPrompt,
            $routed->model,
            $variables,
            true,
            $toolType,
            $callOptions,
        );

        $language = trim((string) ($variables['language'] ?? $variables['content_language'] ?? $variables['locale'] ?? 'vi'));
        $allowedContext = array_values(array_filter([
            (string) ($variables['title'] ?? $variables['post_title'] ?? $variables['article_title'] ?? ''),
            (string) ($variables['primary_keyword'] ?? $variables['focus_keyword'] ?? $variables['keyword'] ?? ''),
            $unit->label,
            $unit->scopeMarkdown(),
        ], static fn (string $v): bool => trim($v) !== ''));

        try {
            (new SectionedFreeSectionValidator)->assertAcceptable($output, $unit, $language, $allowedContext);
        } catch (PromptRunException $exception) {
            $diagnostics = $exception->context;
            unset($diagnostics['rejected_output'], $diagnostics['provider_usage']);

            throw new PromptRunException(
                $exception->getMessage(),
                (int) $exception->getCode(),
                $exception,
                array_merge($exception->context, [
                    'rejected_output' => mb_substr($output, 0, 100000),
                    'rejected_output_truncated' => mb_strlen($output) > 100000,
                    'provider_usage' => is_array($usage) ? $usage : [],
                    'rejection_diagnostics' => $diagnostics,
                ]),
            );
        }

        return [$output, is_array($usage) ? $usage : []];
    }

    /**
     * Explicit sectioned_free branch — isolated from single-pass / paid routing.
     *
     * @param  array<string, mixed>  $variables
     * @return array{0: string, 1: array<string, mixed>|null, 2: string}
     */
    private function executeSectionedFreeGeneration(
        ?ApiConnection $connection,
        SeoPrompt $prompt,
        array $variables,
        bool $isTaskMode,
        string $toolType,
        AiExecutionProfile $profile,
        AiRoutingContext $baseContext,
        ?int $parentPromptResultId = null,
    ): array {
        unset($connection, $isTaskMode);

        // Sectioned shape ≠ freeOnly routing flag. Effective FreeOnly rides on costPolicy
        // (article generation mode / explicit task policy / scope snapshot).
        $sectionContext = new AiRoutingContext(
            userId: $baseContext->userId,
            legacyConnection: $baseContext->legacyConnection,
            allowLegacyFallback: $baseContext->allowLegacyFallback,
            usageModeOverride: $baseContext->usageModeOverride,
            allowedFamilyKeys: $baseContext->allowedFamilyKeys,
            costPolicy: $baseContext->costPolicy,
            preferredModelId: $baseContext->preferredModelId,
            requirePreferredModel: $baseContext->requirePreferredModel,
            itemGenerationMode: $baseContext->itemGenerationMode,
            hookKey: $baseContext->hookKey,
            freeOnly: false,
            isolationMode: 'sectioned_generation',
            generationStrategy: ArticleGenerationStrategy::Sectioned->value,
        );

        // Do NOT pass raw vocabulary into writer context — generator splits artifact itself.
        $outlineOnly = trim((string) (
            $variables['article_outline']
            ?? $variables['outline']
            ?? $variables['article_writing_raw_input']
            ?? $variables['input']
            ?? ''
        ));
        $articleContext = [
            'title' => (string) ($variables['title'] ?? $variables['post_title'] ?? $variables['article_title'] ?? ''),
            'primary_keyword' => (string) ($variables['primary_keyword'] ?? $variables['focus_keyword'] ?? $variables['keyword'] ?? ''),
            'intent' => (string) ($variables['intent'] ?? $variables['search_intent'] ?? $variables['content_intent'] ?? ''),
            'language' => (string) ($variables['language'] ?? $variables['content_language'] ?? 'vi'),
            'outline' => $outlineOnly,
            'article_outline' => (string) ($variables['article_outline'] ?? $outlineOnly),
            'article_vocabulary' => (string) ($variables['article_vocabulary'] ?? ''),
            'input' => $outlineOnly,
            'article_length' => $variables['article_length']
                ?? $variables['target_article_length']
                ?? $variables['resolved_article_length']
                ?? null,
            'target_words' => $variables['article_length']
                ?? $variables['target_article_length']
                ?? $variables['resolved_article_length']
                ?? null,
        ];

        $priorState = SectionedFreeRunState::fromArray(
            is_array($variables['_sectioned_free_state'] ?? null) ? $variables['_sectioned_free_state'] : null,
        );
        $rerunSectionId = trim((string) ($variables['_sectioned_free_rerun_section_id'] ?? ''));
        $runId = trim((string) ($variables['_execution_run_id'] ?? ''));
        if ($runId === '') {
            $runId = uniqid('sf_', true);
        }

        $breadcrumbs = new SectionedFreeBreadcrumbBag;
        $breadcrumbs->push('strategy_resolved', ['value' => ArticleGenerationStrategy::Sectioned->value]);
        $breadcrumbs->push('generation_shape', ['value' => ArticleGenerationShape::Sectioned->value]);
        $breadcrumbs->push('branch_entered', ['class' => self::class.'::executeSectionedFreeGeneration']);

        $tracked = new SectionedFreeTrackedProviderCall($this);
        /** @var list<int> $childPromptResultIds */
        $childPromptResultIds = [];
        $sectionAttemptCounters = [];
        $sectionChildIds = [];

        $sectionExecutor = function (
            SectionedFreeSectionUnit $unit,
            string $sectionPrompt,
        ) use (
            $prompt,
            $variables,
            $toolType,
            $profile,
            $sectionContext,
            $tracked,
            $parentPromptResultId,
            $runId,
            $breadcrumbs,
            &$childPromptResultIds,
            &$sectionAttemptCounters,
            &$sectionChildIds,
        ): array {
            $breadcrumbs->push('section_generation_started', [
                'section_id' => $unit->sectionId,
                'prompt_character_count' => mb_strlen($sectionPrompt),
            ]);

            [$output, $usage, $candidate, $fallbackCount, $reasons, $routingAttempts] = $this->aiModelRouter->executeWithProfile(
                $profile->value,
                $sectionContext,
                function (RoutedAiCandidate $routed) use (
                    $prompt,
                    $variables,
                    $toolType,
                    $sectionPrompt,
                    $unit,
                    $tracked,
                    $parentPromptResultId,
                    $runId,
                    $breadcrumbs,
                    &$childPromptResultIds,
                    &$sectionAttemptCounters,
                    &$sectionChildIds,
                ): array {
                    $sectionAttemptCounters[$unit->sectionId] = (int) ($sectionAttemptCounters[$unit->sectionId] ?? 0) + 1;
                    $attemptNumber = $sectionAttemptCounters[$unit->sectionId];

                    [$out, $callUsage, $child] = $tracked->call(
                        $routed,
                        $prompt,
                        $sectionPrompt,
                        $variables,
                        $toolType,
                        $unit,
                        $attemptNumber,
                        $parentPromptResultId,
                        $runId,
                    );

                    $childId = (int) $child->id;
                    $childPromptResultIds[] = $childId;
                    $sectionChildIds[$unit->sectionId][] = $childId;
                    $breadcrumbs->push('section_provider_call_created', [
                        'section_id' => $unit->sectionId,
                        'prompt_result_id' => $childId,
                        'attempt' => $attemptNumber,
                    ]);

                    return [$out, $callUsage];
                },
            );

            unset($reasons);

            $breadcrumbs->push('section_generation_completed', [
                'section_id' => $unit->sectionId,
                'prompt_result_ids' => $sectionChildIds[$unit->sectionId] ?? [],
            ]);

            $primaryIsFree = (bool) ($variables['primary_is_free'] ?? $candidate->isFree);

            return [
                'output' => $output,
                'model' => $candidate->model,
                'provider' => $candidate->provider,
                'connection_id' => (int) $candidate->connection->id,
                'attempt_count' => max(1, $fallbackCount + 1),
                'fallback_count' => $fallbackCount,
                'prompt_result_ids' => $sectionChildIds[$unit->sectionId] ?? [],
                'usage' => array_merge(is_array($usage) ? $usage : [], [
                    'routing_attempts' => $routingAttempts ?? [],
                    'generation_strategy' => ArticleGenerationStrategy::Sectioned->value,
                    'generation_shape' => ArticleGenerationShape::Sectioned->value,
                    'isolation_mode' => 'sectioned_generation',
                    'primary_is_free' => $primaryIsFree,
                    'section_model_is_free' => $candidate->isFree,
                    'section_id' => $unit->sectionId,
                    'credential_source' => 'configured_connection',
                    'connection_id' => (int) $candidate->connection->id,
                    'prompt_character_count' => mb_strlen($sectionPrompt),
                    'prompt_result_ids' => $sectionChildIds[$unit->sectionId] ?? [],
                ]),
            ];
        };

        $generator = new SectionedFreeArticleGenerator;
        $result = $generator->run(
            $articleContext,
            $sectionExecutor,
            $priorState,
            $rerunSectionId !== '' ? $rerunSectionId : null,
            $runId,
        );

        $breadcrumbs->push('assemble_completed', [
            'words' => (int) ($result['metrics']['final_assembled_word_count'] ?? 0),
        ]);

        $usage = $result['usage'];
        $usage['routing'] = [
            'generation_strategy' => ArticleGenerationStrategy::Sectioned->value,
            'generation_shape' => ArticleGenerationShape::Sectioned->value,
            'generation_shape_source' => (string) ($variables['generation_shape_source'] ?? ArticleGenerationShape::SOURCE_ROUTE_COST_AUTO),
            'isolation_mode' => 'sectioned_generation',
            'primary_model' => $variables['primary_model'] ?? null,
            'primary_model_id' => $variables['primary_model_id'] ?? null,
            'primary_is_free' => (bool) ($variables['primary_is_free'] ?? true),
            'free_only_policy' => (bool) ($variables['free_only_policy'] ?? false),
            'free_only' => (bool) ($variables['free_only_policy'] ?? false),
            'credential_source' => 'configured_connection',
        ];
        $usage['child_prompt_result_ids'] = $childPromptResultIds;
        $usage['breadcrumbs'] = $breadcrumbs->all();
        $usage['parent_prompt_result_id'] = $parentPromptResultId;

        return [$result['assembled'], $usage, $result['last_model']];
    }

    /**
     * Build + verify + execute for ONE route candidate.
     * Rebuilds/recompiles when falling over to a smaller model (no opaque A→B payload reuse).
     *
     * @param  array<string, string>  $variables
     * @return array{0: string, 1: array<string, mixed>|null}
     */
    private function executePlannedRouteAttempt(
        RoutedAiCandidate $routed,
        SeoPrompt $prompt,
        string $baselineCompiled,
        array $variables,
        bool $isTaskMode,
        string $toolType,
    ): array {
        $hookKey = $this->effectiveHookKey($prompt, $variables);
        $routeVariables = $variables;
        $compiled = $this->applyStructuredOutputPromptContract(
            $baselineCompiled,
            $hookKey,
            $routeVariables,
        );

        // Article generation: PromptBudget must not throttle output / skip models / force LongForm split.
        if (ArticleContentGenerationHooks::matches($hookKey)) {
            $callOptions = array_merge($routed->options, [
                'omit_application_output_ceiling' => true,
                'hook_key' => $hookKey,
            ]);

            [$output, $usage] = $this->callProvider(
                $routed->connection,
                $prompt,
                $compiled,
                $routed->model,
                $routeVariables,
                $isTaskMode,
                $toolType,
                $callOptions,
            );
            $usage = is_array($usage) ? $usage : [];
            // Length / terminal truncation MUST throw inside the router attempt so
            // AiModelRouter can failover (PromptHookRuntimeEngine validates after
            // generate() returns — too late for multi-candidate retry).
            $lengthValidation = $this->assertArticleRouteOutputEligibleForFailover($output, $usage, $routeVariables);
            $this->assertGeneratedContentQuality($output, $prompt, $routeVariables);
            $usage['compiled_chars'] = mb_strlen($compiled);
            $usage['article_budget_quarantined'] = true;
            if ($lengthValidation !== null) {
                $usage['length_validation'] = $lengthValidation;
                if (ArticleGenerationLengthValidator::isWarningResult($lengthValidation)) {
                    $usage['warning_code'] = $lengthValidation['warning_code'] ?? ArticleGenerationLengthValidator::WARNING_BELOW_TARGET;
                    $usage['warning_message'] = $lengthValidation['warning_message']
                        ?? ArticleGenerationLengthValidator::UI_WARNING;
                }
            }

            return [$output, $usage];
        }

        $preflight = $this->budgetPreflight();
        $capability = $preflight->capabilities()->resolve($routed);
        $strategy = $preflight->strategies()->forHook($hookKey);

        // Keyword Discovery: shrink batch target to THIS model's output/context capacity.
        if ($hookKey === KeywordDiscoveryBudgetStrategy::HOOK && $strategy instanceof KeywordDiscoveryBudgetStrategy) {
            $requested = max(1, (int) ($variables['count'] ?? $variables['quantity'] ?? $variables['requested_quantity'] ?? 1));
            $immutableTokens = $preflight->estimator()->estimate($baselineCompiled, $capability->estimatorFamily);
            $target = $strategy->resolveBatchTarget($requested, $immutableTokens, 0, $capability);
            if ($target < 1) {
                throw new AiRouteCapabilitySkipException('keyword_batch_does_not_fit_model', null);
            }
            // Exact-count batches (SEO Audit Rewrite: one result per article_ref) cannot be shrunk —
            // skip to the next route that fits instead of contradicting the brief's ref list.
            if ($target < $requested && (string) ($variables['_planning_exact_count'] ?? '') === '1') {
                throw new AiRouteCapabilitySkipException('keyword_batch_does_not_fit_model', null);
            }
            if ($target < $requested) {
                $routeVariables = $variables;
                $routeVariables['count'] = (string) $target;
                $routeVariables['quantity'] = (string) $target;
                $routeVariables['requested_quantity'] = (string) $target;
                $routeVariables['keyword_count'] = (string) $target;
                $compiled = $this->compilePrompt($prompt, $routeVariables);
            }
        }

        $desiredOutputTokens = $strategy->estimateOutputReserve([
            'batch_target' => (int) ($routeVariables['count'] ?? $routeVariables['quantity'] ?? 0),
            'quantity' => (int) ($routeVariables['quantity'] ?? 0),
            'section_count' => max(1, (int) ($routeVariables['section_count'] ?? 1)),
            'block_count' => max(1, (int) ($routeVariables['block_count'] ?? 1)),
            // Internal FAQ Generate only (flag set by its own variables); others keep the registry reserve.
            'requested_output_tokens' => $hookKey === 'article.faq.generate'
                ? (int) ($routeVariables[\Omnichannel\Addons\AiPrompt\Support\FaqPromptSource::OUTPUT_TOKENS_VARIABLE] ?? 0)
                : 0,
        ], $capability);

        $planOptions = [
            'quantity' => (int) ($routeVariables['quantity'] ?? $routeVariables['count'] ?? 0),
            'count' => (int) ($routeVariables['count'] ?? $routeVariables['quantity'] ?? 0),
            'batch_target' => (int) ($routeVariables['count'] ?? $routeVariables['quantity'] ?? 0),
            'continuation_already_inlined' => true,
            'schema_already_inlined' => true,
            'desired_output_tokens' => $desiredOutputTokens,
        ];
        $planOptions['minimum_required_output_tokens'] = max(
            64,
            (int) floor(((int) $planOptions['desired_output_tokens']) * 0.35),
        );

        try {
            $budgetPlan = $preflight->assertSendable($routed, $compiled, $hookKey, $planOptions);
        } catch (PromptBudgetException $exception) {
            $code = (string) ($exception->context['budget_code'] ?? '');
            // Semantic strategies: split+execute on THIS route instead of opaque skip.
            if ($strategy->supportsSplit() && (
                $code === PromptBudgetException::CODE_CONTEXT_BUDGET
                || $code === PromptBudgetException::CODE_OUTPUT_CAPABILITY
            )) {
                return $this->executeSemanticRouteAttempt(
                    $routed,
                    $prompt,
                    $compiled,
                    $routeVariables,
                    $isTaskMode,
                    $toolType,
                    $hookKey,
                    $strategy,
                    $exception,
                );
            }

            throw new AiRouteCapabilitySkipException(
                $code !== '' ? $code : 'budget_mismatch',
                null,
            );
        }

        $callOptions = array_merge($routed->options, [
            'max_output' => $budgetPlan->requestedMaxOutputTokens,
            'budget_plan_id' => $budgetPlan->planId,
            'hook_key' => $hookKey,
            'structured_output' => filter_var($routeVariables['_structured_output'] ?? false, FILTER_VALIDATE_BOOL),
            'structured_strategy' => (string) ($routeVariables['_structured_strategy'] ?? ''),
        ], \Omnichannel\Addons\AiPrompt\Support\ShortPromptHookExecutionBounds::providerOptions(
            $this->executionBoundsKey($hookKey, $routeVariables) ?? $hookKey,
        ));
        $callOptions = $this->withProviderChatOptions($callOptions, $routeVariables, $compiled);

        [$output, $usage] = $this->callProvider(
            $routed->connection,
            $prompt,
            $compiled,
            $routed->model,
            $routeVariables,
            $isTaskMode,
            $toolType,
            $callOptions,
        );
        $usage = is_array($usage) ? $usage : [];
        $usage['budget'] = $budgetPlan->toDiagnostics();
        $usage['compiled_chars'] = mb_strlen($compiled);
        // True provider truncation must fail the physical route inside the router
        // attempt (outline / vocabulary / other hooks) — same contract as article.
        // Budget diagnostics are stamped first so failed attempts retain observability.
        // Short Meta hooks: NIM reasoning may hit max_tokens with finish_reason=length
        // while still returning usable SERP text — accept and let quality/guard decide.
        if (! $this->shortHookUsableDespiteLengthStop($hookKey, $output, $usage)) {
            $this->assertProviderTerminalReasonEligibleForFailover($usage);
        } else {
            $usage['accepted_despite_length_stop'] = true;
        }
        $this->assertStructuredOutputEligibleForFailover($output, $hookKey, $callOptions);
        $this->assertGeneratedContentQuality($output, $prompt, $routeVariables);

        return [$output, $usage];
    }

    /**
     * @param  array<string, mixed>  $usage
     */
    private function shortHookUsableDespiteLengthStop(string $hookKey, string $output, array $usage): bool
    {
        if (! ShortPromptHookExecutionBounds::matches($hookKey)) {
            return false;
        }

        $finish = strtolower(trim((string) ($usage['finish_reason'] ?? '')));
        if ($finish !== 'length' && $finish !== 'max_tokens') {
            return false;
        }

        $text = trim($output);
        if ($text === '' || mb_strlen($text) < 50) {
            return false;
        }

        if (str_contains(strtolower($hookKey), 'meta_description')
            && MetaDescriptionOutputGuard::looksLikePromptInstruction($text)
        ) {
            return false;
        }

        $candidate = str_contains(strtolower($hookKey), 'meta_description')
            ? trim(MetaDescriptionOutputGuard::extractCandidate($text))
            : $text;

        return $candidate !== '' && mb_strlen($candidate) >= 50;
    }

    /** @param array<string, mixed> $variables */
    private function effectiveHookKey(SeoPrompt $prompt, array $variables): string
    {
        return trim((string) ($variables['_hook_key'] ?? $prompt->hook_key ?? ''));
    }

    /** @param array<string, mixed> $variables */
    private function applyStructuredOutputPromptContract(
        string $compiledPrompt,
        string $hookKey,
        array $variables,
    ): string {
        if ($hookKey !== 'article.faq.generate'
            || ! filter_var($variables['_structured_output'] ?? false, FILTER_VALIDATE_BOOL)
        ) {
            return $compiledPrompt;
        }

        $hasCanonicalFaqSchema = str_contains($compiledPrompt, self::FAQ_STRUCTURED_OUTPUT_CONTRACT_MARKER)
            || (stripos($compiledPrompt, 'json') !== false
                && str_contains($compiledPrompt, '"faqs"')
                && str_contains($compiledPrompt, '"question"')
                && str_contains($compiledPrompt, '"answer"'));
        if ($hasCanonicalFaqSchema) {
            return $compiledPrompt;
        }

        $contract = <<<'PROMPT'
FAQ_JSON_OUTPUT_CONTRACT_V1
Return ONLY valid JSON.

Required JSON object schema:
{
  "faqs": [
    {
      "question": "...",
      "answer": "..."
    }
  ]
}

Generate 4-6 distinct FAQ items. Keep answers concise.
Do not output markdown fences or text outside the JSON object.
PROMPT;

        return rtrim($compiledPrompt)."\n\n".$contract;
    }

    /** @param array<string, mixed> $options */
    private function assertStructuredOutputEligibleForFailover(string $output, string $hookKey, array $options): void
    {
        if (($options['structured_output'] ?? false) !== true) {
            return;
        }

        $json = trim($output);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/isu', $json, $match) === 1) {
            $json = trim((string) $match[1]);
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            $code = $hookKey === 'article.faq.generate' ? 'FAQ_INVALID_JSON' : 'INVALID_OUTPUT';
            throw new InvalidOutput($code.': provider returned malformed structured JSON.');
        }

        if (! is_array($decoded)) {
            $code = $hookKey === 'article.faq.generate' ? 'FAQ_INVALID_JSON' : 'INVALID_OUTPUT';
            throw new InvalidOutput($code.': provider structured output must be a JSON object.');
        }
        if ($hookKey === 'article.faq.generate') {
            $rows = $decoded['faqs'] ?? null;
            if (! is_array($rows) || $rows === []) {
                throw new InvalidOutput('FAQ_INVALID_JSON: expected a non-empty faqs array.');
            }
            foreach ($rows as $row) {
                if (! is_array($row)
                    || trim((string) ($row['question'] ?? '')) === ''
                    || trim((string) ($row['answer'] ?? '')) === ''
                ) {
                    throw new InvalidOutput('FAQ_INVALID_JSON: every FAQ requires question and answer.');
                }
            }
        }
        if ($hookKey === 'site.cta.templates.generate') {
            $rows = $decoded['templates'] ?? null;
            if (! is_array($rows) || $rows === []) {
                throw new InvalidOutput('CTA_TEMPLATES_INVALID_JSON: expected a non-empty templates array.');
            }
            foreach ($rows as $row) {
                if (! is_array($row) || trim((string) ($row['content'] ?? '')) === '') {
                    throw new InvalidOutput('CTA_TEMPLATES_INVALID_JSON: every CTA template requires non-empty content.');
                }
            }
        }
    }

    /**
     * @param  array<string, string>  $variables
     * @return array{0: string, 1: array<string, mixed>|null}
     */
    private function executeSemanticRouteAttempt(
        RoutedAiCandidate $routed,
        SeoPrompt $prompt,
        string $compiled,
        array $variables,
        bool $isTaskMode,
        string $toolType,
        string $hookKey,
        object $strategy,
        PromptBudgetException $budgetException,
    ): array {
        $executor = new SemanticSplitExecutor($this->budgetPreflight());
        $ledger = PromptChunkLedger::fromMetadata([
            'chunk_ledger' => is_array($variables['_chunk_ledger'] ?? null) ? $variables['_chunk_ledger'] : [],
        ]);
        $ledger->setRun((string) ($variables['_execution_run_id'] ?? uniqid('run_', true)), $hookKey);

        $providerCall = function (string $chunkPrompt, array $options) use (
            $routed,
            $prompt,
            $variables,
            $isTaskMode,
            $toolType,
        ): array {
            [$chunkOutput, $chunkUsage] = $this->callProvider(
                $routed->connection,
                $prompt,
                $chunkPrompt,
                $routed->model,
                $variables,
                $isTaskMode,
                $toolType,
                array_merge($routed->options, $options),
            );
            $chunkUsage = is_array($chunkUsage) ? $chunkUsage : [];
            $this->assertProviderTerminalReasonEligibleForFailover($chunkUsage);

            return [$chunkOutput, $chunkUsage];
        };

        try {
            if ($strategy instanceof LongFormArticleSplitStrategy) {
                [$output, $meta, $ledger] = $executor->executeLongForm(
                    $routed,
                    $strategy,
                    [
                        'title' => (string) ($variables['title'] ?? $variables['article_title'] ?? ''),
                        'keyword' => (string) ($variables['primary_keyword'] ?? $variables['keyword'] ?? ''),
                        'language' => (string) ($variables['language'] ?? 'vi'),
                        'outline' => (string) ($variables['outline'] ?? $variables['source'] ?? $compiled),
                        'body' => (string) ($variables['body'] ?? ''),
                    ],
                    $ledger,
                    $providerCall,
                );
            } elseif ($strategy instanceof HtmlSafeRewriteSplitStrategy) {
                [$output, $meta, $ledger] = $executor->executeHtmlSafe(
                    $routed,
                    $strategy,
                    [
                        'source' => (string) ($variables['source'] ?? $variables['content'] ?? $compiled),
                        'instructions' => (string) ($variables['instructions'] ?? ''),
                        'glossary' => (string) ($variables['glossary'] ?? ''),
                        'language' => (string) ($variables['language'] ?? 'vi'),
                    ],
                    $ledger,
                    $providerCall,
                );
            } elseif ($strategy instanceof KeywordDiscoveryBudgetStrategy) {
                // Already shrunk; still oversized → skip this route (not provider failure).
                throw new AiRouteCapabilitySkipException(
                    (string) ($budgetException->context['budget_code'] ?? 'keyword_still_oversize'),
                    null,
                );
            } else {
                throw new AiRouteCapabilitySkipException(
                    (string) ($budgetException->context['budget_code'] ?? 'budget_mismatch'),
                    null,
                );
            }
        } catch (PromptBudgetException $exception) {
            // Merge/structure failure — stop, never fallback.
            throw $exception;
        }

        $this->assertGeneratedContentQuality($output, $prompt, $variables);
        $usage = [
            'budget' => $budgetException->context['budget'] ?? [],
            'semantic_split' => $meta,
            'chunk_ledger' => $ledger->toArray(),
            'compiled_chars' => mb_strlen($compiled),
        ];

        return [$output, $usage];
    }

    /**
     * @param  array<string, string>  $variables
     * @return array{0: string, 1: array<string, mixed>|null}
     */
    private function callProvider(
        ApiConnection $connection,
        SeoPrompt $prompt,
        string $compiled,
        string $model,
        array $variables,
        bool $isTaskMode,
        string $toolType = 'default',
        array $options = [],
    ): array {
        if ($toolType === 'video') {
            throw new PromptRunException(
                'Công cụ Video: dùng model Veo (veo-3.1-generate-preview, …) — chưa tích hợp poll async trong Prompt. '
                .'Tạm thời dán URL video vào PARENT_RESULT hoặc chọn Hình ảnh (Imagen / Nano Banana).',
            );
        }

        if ($this->mediaGeneration->shouldUseImagePipeline($prompt, $toolType)) {
            $media = $this->mediaGeneration->executeImage($connection, $prompt, $compiled, $variables);

            return [$media['url'], $media['usage'], $media['model_used']];
        }

        $options = $this->withProviderChatOptions($options, $variables, $compiled);

        try {
            $this->aiProviderResolver->assertTextReady((string) $connection->provider);
        } catch (RuntimeException $exception) {
            $meta = is_array($connection->metadata) ? $connection->metadata : [];
            $templateBacked = is_array($meta['provider_template'] ?? null)
                || ApiConnectionProviders::allowsTemplateBackedText(
                    (string) $connection->provider,
                    (int) ($connection->user_id ?? 0),
                );
            if (! $templateBacked) {
                throw new PromptRunException($exception->getMessage());
            }
        }

        [$text, $usage] = match ($connection->provider) {
            ApiConnectionProviders::GEMINI => $this->callGemini($connection, $compiled, $model, $options),
            ApiConnectionProviders::CLAUDE => $this->callClaude($prompt, $variables, $model, $isTaskMode, $compiled, $options),
            ApiConnectionProviders::DEEPSEEK => $this->deepSeekClient->generate($connection, $compiled, $model, $options),
            default => app(\Omnichannel\Addons\AiPrompt\Services\ProviderTemplates\OpenAiCompatibleProtocolAdapter::class)
                ->generate($connection, $compiled, $model, $options),
        };

        $usage = is_array($usage)
            ? (new \Omnichannel\Addons\AiPrompt\Support\AiProviderTerminalReasonNormalizer)->stampUsage($usage)
            : $usage;

        return [$text, $usage];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{0: string, 1: array<string, mixed>|null}
     */
    private function callGemini(ApiConnection $connection, string $prompt, string $model, array $options = []): array
    {
        return $this->geminiClient->generate($connection, $prompt, $model, $options);
    }

    /**
     * @param  array<string, mixed>  $variables
     */
    private function routingContextForPrompt(
        SeoPrompt $prompt,
        ?ApiConnection $connection,
        bool $isImagePipeline,
        array $variables = [],
    ): AiRoutingContext {
        unset($isImagePipeline);
        // Modern hooks: AI Center model order is SSOT. Prompt-level
        // routing_family_key / usage_mode must not filter or reorder candidates.
        // legacyConnection remains last-resort only when resolveAll has no targets.
        $explicitConnectionId = (int) ($variables['_explicit_connection_id'] ?? $variables['explicit_connection_id'] ?? 0);
        if ($explicitConnectionId <= 0 && $prompt->routing_mode === 'override' && (int) $prompt->ai_connection_id > 0) {
            $explicitConnectionId = (int) $prompt->ai_connection_id;
        }

        if ($explicitConnectionId > 0) {
            $explicitConn = ApiConnection::query()->find($explicitConnectionId);
            if (! $explicitConn instanceof ApiConnection || (string) $explicitConn->status !== 'active') {
                throw new PromptRunException("NO_AI_CONNECTION: Explicit connection [{$explicitConnectionId}] not found or inactive.");
            }
            $connection = $explicitConn;
        }

        $preferredModelId = (int) ($variables['_item_model_override_id'] ?? 0);
        $modelMode = strtolower(trim((string) ($variables['_item_model_override_mode'] ?? '')));
        $generationMode = trim((string) ($variables['_item_generation_mode'] ?? ''));
        if ($generationMode === ''
            && (int) ($variables['project_task_id'] ?? $variables['_seo_project_task_id'] ?? 0) > 0
        ) {
            $aiGenMode = strtolower(trim((string) ($variables['ai_generation_mode'] ?? '')));
            $aiCostPolicy = strtolower(trim((string) ($variables['ai_cost_policy'] ?? '')));
            if (in_array($aiGenMode, ['normal', 'paid', 'paid_preferred'], true)
                || in_array($aiCostPolicy, ['default', 'normal', 'paid', 'paid_preferred'], true)
            ) {
                $generationMode = 'paid_preferred';
            }
        }

        $hookKey = trim((string) ($variables['_hook_key'] ?? $prompt->hook_key ?? ''));

        $effectivePolicy = (new EffectiveAiCostPolicyResolver)->resolve(
            contextPolicy: AiCostPolicyScope::current(),
            explicitFreeOnlyFlag: false,
            hookKey: $hookKey !== '' ? $hookKey : null,
            variables: $variables,
        );

        $boundsKey = $this->executionBoundsKey($hookKey, $variables);
        $isShortHook = $boundsKey !== null;

        return new AiRoutingContext(
            userId: app(AiRoutingOwnerResolver::class)->resolve(
                explicitUserId: null,
                prompt: $prompt,
                connection: $connection,
            ),
            legacyConnection: $connection,
            allowLegacyFallback: $explicitConnectionId <= 0,
            usageModeOverride: null,
            allowedFamilyKeys: null,
            costPolicy: $effectivePolicy,
            preferredModelId: $preferredModelId > 0 ? $preferredModelId : null,
            requirePreferredModel: $preferredModelId > 0 && $modelMode === 'required',
            itemGenerationMode: $generationMode !== '' ? $generationMode : null,
            hookKey: $hookKey !== '' ? $hookKey : null,
            freeOnly: $effectivePolicy->isFreeOnly(),
            generationStrategy: isset($variables['generation_strategy'])
                ? (string) $variables['generation_strategy']
                : (isset($variables['generation_shape']) ? (string) $variables['generation_shape'] : null),
            canonicalPromptKey: $hookKey !== '' ? $hookKey : null,
            promptTaskType: isset($variables['_execution_stage'])
                ? (string) $variables['_execution_stage']
                : ($hookKey !== '' ? $hookKey : null),
            maxAiAttempts: $isShortHook ? ShortPromptHookExecutionBounds::MAX_AI_ATTEMPTS : null,
            maxFreeAttempts: $isShortHook ? ShortPromptHookExecutionBounds::MAX_FREE_ATTEMPTS : null,
            correlationId: isset($variables['_correlation_id'])
                ? (string) $variables['_correlation_id']
                : (isset($variables['correlation_id']) ? (string) $variables['correlation_id'] : null),
            workflowRunId: isset($variables['_workflow_run_id']) && is_numeric($variables['_workflow_run_id'])
                ? (int) $variables['_workflow_run_id']
                : (isset($variables['run_id']) && is_numeric($variables['run_id']) ? (int) $variables['run_id'] : null),
            projectItemId: isset($variables['_project_item_id']) && is_numeric($variables['_project_item_id'])
                ? (int) $variables['_project_item_id']
                : (isset($variables['project_item_id']) && is_numeric($variables['project_item_id'])
                    ? (int) $variables['project_item_id']
                    : null),
            workflowNodeId: isset($variables['_workflow_node_id'])
                ? (string) $variables['_workflow_node_id']
                : (isset($variables['node_id']) ? (string) $variables['node_id'] : null),
            retryAttempt: isset($variables['_retry_attempt']) && is_numeric($variables['_retry_attempt'])
                ? (int) $variables['_retry_attempt']
                : (isset($variables['attempt']) && is_numeric($variables['attempt']) ? (int) $variables['attempt'] : null),
            executionTransport: $isShortHook ? AiExecutionTransport::Interactive : null,
            explicitConnectionId: $explicitConnectionId > 0 ? $explicitConnectionId : null,
            executionBoundsKey: $boundsKey,
        );
    }

    /**
     * Short interactive bounds key: the prompt hook when it is a short hook, else an explicit
     * `_execution_bounds_key` (editor callers whose Settings-bound prompt has no hook_key).
     * Bounds only — hook-keyed output budget / validation stay on the real hook key.
     *
     * @param  array<string, mixed>  $variables
     */
    private function executionBoundsKey(string $hookKey, array $variables): ?string
    {
        if ($hookKey !== '' && ShortPromptHookExecutionBounds::matches($hookKey)) {
            return $hookKey;
        }
        $explicit = trim((string) ($variables['_execution_bounds_key'] ?? ''));

        return $explicit !== '' && ShortPromptHookExecutionBounds::matches($explicit) ? $explicit : null;
    }

    /**
     * @param  array<string, string>  $variables
     * @return array{0: string, 1: array<string, mixed>|null}
     */
    /**
     * @param  array<string, mixed>  $options
     */
    private function callClaude(
        SeoPrompt $prompt,
        array $variables,
        string $model,
        bool $isTaskMode,
        string $compiled = '',
        array $options = [],
    ): array {
        $inputData = trim((string) ($variables['input'] ?? ''));

        return $this->aiExecution->executeClaude(
            $prompt,
            $inputData !== '' ? $inputData : null,
            $isTaskMode,
            $variables,
            $model !== '' ? $model : null,
            trim($compiled) !== '' ? $compiled : null,
            $options,
        );
    }

    private function enforceMediaOnlyOutput(string $output, string $toolType): string
    {
        $tool = ImageToolType::fromMixed($toolType);
        if (! $tool->isMediaTool()) {
            return $output;
        }

        $firstLine = trim(explode("\n", trim($output), 2)[0] ?? '');
        $isUrl = str_starts_with($firstLine, '/storage/') || (bool) preg_match('#^https?://#i', $firstLine);

        if (! $isUrl) {
            throw new PromptRunException(
                $tool->isImagePipeline()
                    ? 'Hình ảnh lỗi: không nhận được file ảnh hợp lệ từ AI.'
                    : 'Video lỗi: không nhận được URL video hợp lệ từ AI.',
            );
        }

        return $firstLine;
    }

    /**
     * True provider truncation only (finish_reason=length/max_tokens, truncated flag,
     * normalized provider_terminal_reason=output_truncated). Route-recoverable —
     * must throw inside the physical attempt so AiModelRouter can failover.
     *
     * Does NOT enforce article word-count / below-target warning semantics.
     *
     * @param  array<string, mixed>  $usage
     */
    private function assertProviderTerminalReasonEligibleForFailover(array $usage): void
    {
        $finishReason = isset($usage['finish_reason']) ? (string) $usage['finish_reason'] : null;
        $truncatedFlag = (bool) ($usage['truncated'] ?? false);
        $terminalNormalizer = new \Omnichannel\Addons\AiPrompt\Support\AiProviderTerminalReasonNormalizer;
        $terminalFromUsage = $terminalNormalizer->normalizeFromUsage($usage, truncatedFlag: $truncatedFlag);
        $isTruncated = $terminalFromUsage === \Omnichannel\Addons\AiPrompt\Support\AiProviderTerminalReason::OutputTruncated
            || ArticleGenerationLengthValidator::isProviderLengthTruncation($finishReason, $truncatedFlag);

        if (! $isTruncated) {
            return;
        }

        $finishLabel = $finishReason !== null && $finishReason !== ''
            ? $finishReason
            : 'provider_truncated_flag';
        throw new OutputTruncated(
            'OUTPUT_TRUNCATED: provider terminal reason=output_truncated (finish_reason='.$finishLabel.').',
            \Omnichannel\Addons\AiPrompt\Support\AiProviderTerminalReason::OutputTruncated,
            $finishReason,
            $usage,
        );
    }

    /**
     * Article writing length / provider-length-stop gates that must participate in
     * AiModelRouter failover. Throws OutputTruncated (recoverable) only for true
     * truncation / below-hard-floor. Below-target usable articles return warning meta.
     *
     * @param  array<string, mixed>  $usage
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>|null
     */
    private function assertArticleRouteOutputEligibleForFailover(
        string $output,
        array $usage,
        array $variables,
    ): ?array {
        $this->assertProviderTerminalReasonEligibleForFailover($usage);

        $target = $this->resolveArticleLengthTargetWords($variables);
        if ($target <= 0) {
            return null;
        }

        return (new ArticleGenerationLengthValidator)->assertAcceptable($output, $target);
    }

    /**
     * @param  array<string, mixed>  $variables
     */
    private function resolveArticleLengthTargetWords(array $variables): int
    {
        foreach ([
            'article_length',
            'target_article_length',
            'resolved_article_length',
            'target_words',
        ] as $key) {
            if (! array_key_exists($key, $variables) || $variables[$key] === null || $variables[$key] === '') {
                continue;
            }
            $raw = $variables[$key];
            if (is_numeric($raw)) {
                $target = (int) $raw;
                if ($target > 0) {
                    return $target;
                }
            }
            if (is_string($raw) && preg_match('/(\d+)/', $raw, $matches) === 1) {
                $target = (int) $matches[1];
                if ($target > 0) {
                    return $target;
                }
            }
        }

        return 0;
    }

    /**
     * Reject clearly corrupted full-article AI output (typed output failure — no route fallback).
     *
     * @param  array<string, mixed>  $variables
     */
    private function assertGeneratedContentQuality(string $output, SeoPrompt $prompt, array $variables): void
    {
        $hookKey = trim((string) ($prompt->hook_key ?? $variables['_hook_key'] ?? ''));
        if (str_contains(strtolower($hookKey), 'meta_description')) {
            $candidate = MetaDescriptionOutputGuard::extractCandidate($output);
            $title = trim((string) ($variables['title'] ?? $variables['post_title'] ?? ''));
            if ($candidate === ''
                || MetaDescriptionOutputGuard::looksLikePromptInstruction($candidate)
                || MetaDescriptionOutputGuard::looksLikeTitleRestatement($candidate, $title)
            ) {
                // Fail the physical route so AiModelRouter can failover — do not treat
                // instruction echo as a successful Meta Description generation.
                throw new PromptRunException(
                    'Meta description output looks like prompt instructions, not SEO copy.',
                );
            }

            return;
        }

        if (! in_array($hookKey, [
            'article.content.generate',
            'article.content.improve',
        ], true)) {
            return;
        }

        $language = ArticleLanguageCode::normalize((string) (
            $variables['language']
            ?? $variables['content_language']
            ?? $variables['article_language']
            ?? ''
        ));

        $result = app(GeneratedContentQualityValidator::class)->validate($output, [
            'language' => $language !== '' ? $language : 'vi',
            'hook_key' => $hookKey,
            'is_html' => false,
        ]);

        if (app(LanguageIssueFeatureFlags::class)->nonBlockingEnabled()) {
            $softened = false;
            $issues = array_map(static function (array $issue) use (&$softened): array {
                if (($issue['rule'] ?? '') === 'unexpected_script'
                    && ($issue['severity'] ?? '') === GeneratedContentQualityResult::SEVERITY_REJECT
                ) {
                    $issue['severity'] = GeneratedContentQualityResult::SEVERITY_WARNING;
                    $softened = true;
                }

                return $issue;
            }, $result->issues);
            if ($softened) {
                logger()->warning('writing.language_issue.non_blocking', [
                    'hook_key' => $hookKey,
                    'rule' => 'unexpected_script',
                    'sample' => $result->primarySample(),
                ]);
                $result = GeneratedContentQualityResult::fromIssues($issues);
            }
        }

        if ($result->passed) {
            // Warnings stay soft — do not fail the attempt.
            if ($result->issues !== []) {
                logger()->info('AI content quality warnings', [
                    'hook_key' => $hookKey,
                    'issues' => array_map(
                        static fn (array $issue): array => [
                            'rule' => $issue['rule'] ?? '',
                            'severity' => $issue['severity'] ?? '',
                            'sample' => mb_substr((string) ($issue['sample'] ?? ''), 0, 80),
                        ],
                        $result->issues,
                    ),
                ]);
            }

            return;
        }

        $rules = $result->rejectRules();
        $sample = $result->primarySample();

        throw new PromptRunException(
            'Content quality rejected: '.implode(',', $rules !== [] ? $rules : ['output_quality'])
                .($sample !== '' ? ' — '.$sample : ''),
            0,
            null,
            [
                'classification' => AiFailureClass::OutputQuality->value,
                'retryable' => false,
                'quality_rules' => $rules,
                'quality_sample' => $sample,
                'user_message' => 'AI output failed content quality checks.',
            ],
        );
    }

    /**
     * Persist failure + routing diagnostics so History/syncRoutingAttempts are not empty
     * when the router exhausts (AiRoutesExhaustedException carries the full attempt log).
     */
    private function markPromptResultFailed(PromptResult $result, \Throwable $exception): void
    {
        $usage = is_array($result->token_usage) ? $result->token_usage : [];
        $snapshot = is_array($result->input_snapshot) ? $result->input_snapshot : [];

        if ($exception instanceof AiRoutesExhaustedException) {
            $ctx = $exception->context;
            $routingAttempts = is_array($ctx['routing_attempts'] ?? null) ? $ctx['routing_attempts'] : [];
            $usage['routing'] = array_merge(is_array($usage['routing'] ?? null) ? $usage['routing'] : [], [
                'routing_attempts' => $routingAttempts,
                'routing_plan' => is_array($ctx['routing_plan'] ?? null) ? $ctx['routing_plan'] : null,
                'routing_mode' => is_string($ctx['routing_mode'] ?? null) ? $ctx['routing_mode'] : null,
                'routing_decision_source' => is_string($ctx['routing_decision_source'] ?? null)
                    ? $ctx['routing_decision_source']
                    : null,
                'correlation_id' => is_string($ctx['correlation_id'] ?? null) ? $ctx['correlation_id'] : null,
                'routing_terminal_reason' => is_string($ctx['routing_terminal_reason'] ?? null)
                    ? $ctx['routing_terminal_reason']
                    : 'routes_exhausted',
                'primary_failure' => is_array($ctx['normalized_failure'] ?? null) ? $ctx['normalized_failure'] : null,
                'budget' => [
                    'max_ai_attempts' => $ctx['max_ai_attempts'] ?? null,
                    'max_free_attempts' => $ctx['max_free_attempts'] ?? null,
                    'effective_max_free_attempts' => $ctx['effective_max_free_attempts'] ?? null,
                    'reserved_paid_slots' => $ctx['reserved_paid_slots'] ?? null,
                    'required_paid_fallback_reserve' => $ctx['required_paid_fallback_reserve'] ?? null,
                    'free_attempts' => $ctx['free_attempts'] ?? null,
                    'paid_attempts' => $ctx['paid_attempts'] ?? null,
                    'actual_attempts' => $ctx['actual_attempts'] ?? $ctx['attempt_count'] ?? null,
                ],
                'exhaustion_kind' => $ctx['exhaustion_kind'] ?? null,
                'profile' => $ctx['profile'] ?? null,
                'hook_key' => $ctx['hook_key'] ?? null,
                'model_area' => $ctx['profile'] ?? null,
                'cost_policy' => $ctx['cost_policy'] ?? null,
                'attemptable_paid_existed' => $ctx['attemptable_paid_existed'] ?? null,
                'attemptable_paid_count' => $ctx['attemptable_paid_count'] ?? null,
            ]);
            if (is_array($ctx['normalized_failure'] ?? null)) {
                $usage['normalized_failure'] = $ctx['normalized_failure'];
            }

            $hook = trim((string) ($ctx['hook_key'] ?? ''));
            if ($hook !== '' && trim((string) ($snapshot['hook_key'] ?? '')) === '') {
                $snapshot['hook_key'] = $hook;
                $snapshot['stage'] = $hook;
            }
        }

        $payload = [
            'status' => 'failed',
            'error_message' => $this->sanitizeErrorMessage(
                $exception instanceof PromptRunException
                    ? $exception->getMessage()
                    : $exception->getMessage()
            ),
            'finished_at' => now(),
        ];
        if ($usage !== []) {
            $payload['token_usage'] = $this->sanitizeTokenUsage($usage);
        }
        if ($snapshot !== (is_array($result->input_snapshot) ? $result->input_snapshot : [])) {
            $payload['input_snapshot'] = $this->sanitizeInputSnapshot($snapshot);
        }

        $result->update($payload);
    }

    private function rethrowWithPromptResultId(\Throwable $exception, int $promptResultId): PromptRunException
    {
        if ($exception instanceof AiRoutesExhaustedException) {
            $diagnostics = [];
            foreach ($exception->context as $key => $value) {
                if (! is_string($key) || in_array($key, [
                    'classification',
                    'user_message',
                    'technical_details',
                    'retryable',
                    'attempt_count',
                    'routing_attempts',
                    'prompt_result_id',
                ], true)) {
                    continue;
                }
                $diagnostics[$key] = $value;
            }

            return new AiRoutesExhaustedException(
                attemptCount: (int) ($exception->context['attempt_count'] ?? 0),
                routingAttempts: is_array($exception->context['routing_attempts'] ?? null)
                    ? $exception->context['routing_attempts']
                    : [],
                previous: $exception,
                promptResultId: $promptResultId > 0 ? $promptResultId : null,
                diagnostics: $diagnostics,
            );
        }

        if ($exception instanceof PromptRunException) {
            return new PromptRunException(
                $exception->getMessage(),
                (int) $exception->getCode(),
                $exception,
                array_merge($exception->context, $promptResultId > 0 ? ['prompt_result_id' => $promptResultId] : []),
            );
        }

        return new PromptRunException(
            $exception->getMessage(),
            (int) $exception->getCode(),
            $exception,
            $promptResultId > 0 ? ['prompt_result_id' => $promptResultId] : [],
        );
    }
}
