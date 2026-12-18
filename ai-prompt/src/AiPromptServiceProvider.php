<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt;

use App\Core\Capability\CapabilityRegistry;
use App\Core\Settings\SettingsSectionRegistry;
use Illuminate\Support\ServiceProvider;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookBindingRunner;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookExplicitBindingExecutor;
use Omnichannel\Addons\AiPrompt\Services\AiCenterModelPresenter;
use Omnichannel\Addons\AiPrompt\Services\AiModelInventory;
use Omnichannel\Addons\AiPrompt\Services\AiModelPriorityService;
use Omnichannel\Addons\AiPrompt\Services\AiRoutingTargetService;
use Omnichannel\Addons\AiPrompt\Services\Contracts\DomainPromptContextFieldPatcher;
use Omnichannel\Addons\AiPrompt\Services\Contracts\WordPressFieldSyncAccessChecker;
use Omnichannel\Addons\AiPrompt\Services\SiteDomainPromptContextService;
use Omnichannel\Addons\AiPrompt\Services\WordPressFieldSyncAccessGate;
use Omnichannel\Addons\AiPrompt\Settings\AiCoreSettingsContributor;
use Omnichannel\Addons\SiteSync\Services\Profile\Contracts\WordPressSiteProfileSource;
use Omnichannel\Addons\SiteSync\Services\Profile\WordPressSiteProfileReader;

/**
 * Peer addon skeleton: registers capabilities into Client Core.
 * Implementation still migrating out of SeoContentAi legacy monolith.
 */
final class AiPromptServiceProvider extends ServiceProvider
{
    public const SLUG = 'ai-prompt';

    public function register(): void
    {
        $this->registerCapabilities();
        $this->registerPromptHookRuntimeBindings();
        $this->app->bind(WordPressSiteProfileSource::class, WordPressSiteProfileReader::class);
        $this->app->bind(
            \Omnichannel\Addons\AiPrompt\Contracts\GoogleDriveStorage::class,
            \Omnichannel\Addons\AiPrompt\Services\GoogleDrive\GoogleDriveStorageGateway::class,
        );
        $this->app->bind(DomainPromptContextFieldPatcher::class, SiteDomainPromptContextService::class);
        $this->app->bind(WordPressFieldSyncAccessChecker::class, WordPressFieldSyncAccessGate::class);
        $this->app->bind(PromptHookBindingRunner::class, PromptHookExplicitBindingExecutor::class);
        $this->app->bind(
            \Omnichannel\Addons\Seo\Contracts\ResolvesSettingsPromptHook::class,
            \Omnichannel\Addons\AiPrompt\Services\PromptOwnership\PromptBindingResolver::class,
        );
        $this->app->bind(
            \Omnichannel\Addons\AiPrompt\Contracts\ArticleBodyPublishPort::class,
            \Omnichannel\Addons\AiPrompt\Services\PromptTestPublishService::class,
        );
        $this->app->bind(
            \App\Api\ExternalAgent\Contracts\ExternalAgentPromptMcpProvider::class,
            \Omnichannel\Addons\AiPrompt\Services\ExternalAgent\ExternalAgentPromptMcpService::class,
        );
        if (class_exists(\Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentObjectDataService::class)) {
            $this->app->bind(
                \App\Api\ExternalAgent\Contracts\ExternalAgentObjectDataProvider::class,
                \Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentObjectDataService::class,
            );
        }
        if (class_exists(\Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentResultWriteService::class)) {
            $this->app->bind(
                \App\Api\ExternalAgent\Contracts\ExternalAgentResultWriteProvider::class,
                \Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentResultWriteService::class,
            );
        }
        $this->app->scoped(AiModelPriorityService::class);
        $this->app->scoped(\Omnichannel\Addons\AiPrompt\Services\ModelCapabilityRegistry::class);
        $this->app->scoped(\Omnichannel\Addons\AiPrompt\Services\ModelContextCapabilityResolver::class);
        $this->app->scoped(AiRoutingTargetService::class);
        $this->app->terminating(static function (): void {
            \Omnichannel\Addons\AiPrompt\Services\ModelCapabilityRegistry::flushRequestMemo();
            \Omnichannel\Addons\AiPrompt\Services\ModelContextCapabilityResolver::flushRequestMemo();
        });
        $this->app->singleton(\Omnichannel\Addons\AiPrompt\Services\RouteCapacity\AiProviderBalanceSnapshotCache::class);
        $this->app->singleton(\Omnichannel\Addons\AiPrompt\Services\RouteCapacity\AiRouteCapacityPolicy::class);
        $this->app->scoped(\Omnichannel\Addons\AiPrompt\Services\CanonicalAiRouteResolver::class);
        $this->app->scoped(AiCenterModelPresenter::class);
        $this->app->scoped(AiModelInventory::class);
        $this->app->scoped(\Omnichannel\Addons\AiPrompt\Services\AiConnectionPresenter::class);
        $this->app->scoped(\Omnichannel\Addons\AiPrompt\Services\AiExecutionTargetPresenter::class);
        $this->app->singleton(AiCoreSettingsContributor::class);
        $this->app->bind(
            \Omnichannel\Addons\AiPrompt\Contracts\FirstAttemptableAiRouteResolver::class,
            \Omnichannel\Addons\AiPrompt\Services\AiModelRouterService::class,
        );
        $this->app->singleton(\Omnichannel\Addons\AiPrompt\Services\InteractivePromptExecutor::class);
        $this->app->singleton(\Omnichannel\Addons\AiPrompt\Services\PromptRoutingPolicyResolver::class);
        $this->app->singleton(\Omnichannel\Addons\AiPrompt\Services\EffectiveAiRoutingPolicyResolver::class);
        $this->app->bind(
            \Omnichannel\Addons\AiPrompt\Services\GenerationShapeResolver::class,
            static fn ($app) => new \Omnichannel\Addons\AiPrompt\Services\GenerationShapeResolver(
                $app->make(\Omnichannel\Addons\AiPrompt\Contracts\FirstAttemptableAiRouteResolver::class),
            ),
        );
        $this->app->bind(
            \Omnichannel\Addons\AiPrompt\Services\ArticleGenerationExecutionPlanner::class,
            static fn ($app) => new \Omnichannel\Addons\AiPrompt\Services\ArticleGenerationExecutionPlanner(
                $app->make(\Omnichannel\Addons\AiPrompt\Contracts\FirstAttemptableAiRouteResolver::class),
                $app->make(\Omnichannel\Addons\AiPrompt\Services\GenerationShapeResolver::class),
            ),
        );
        $this->app->singleton(
            \Omnichannel\Addons\AiPrompt\Contracts\DecisionModelSource::class,
            \Omnichannel\Addons\AiPrompt\Services\DecisionModelResolver::class,
        );
        $this->app->singleton(
            \Omnichannel\Addons\AiPrompt\Contracts\DecisionModelCompletion::class,
            \Omnichannel\Addons\AiPrompt\Services\DecisionModelCompletionService::class,
        );
        $this->app->singleton(
            \Omnichannel\Addons\AiPrompt\Contracts\AnswerTextCompletion::class,
            \Omnichannel\Addons\AiPrompt\Services\AnswerTextCompletionService::class,
        );
        $this->registerSystemPorts();
        $this->registerLegacyAliases();
    }

    /**
     * Prompt Hook runtime must resolve without the DB-gated seo-content-ai compat provider.
     * Fresh installs leave services.is_active=false; ai-prompt still registers early via addon.json.
     */
    private function registerPromptHookRuntimeBindings(): void
    {
        $this->app->singleton(
            \Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookDefinitionLoader::class,
            static function (): \Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookDefinitionLoader {
                return new \Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookDefinitionLoader(
                    \Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookDefinitionLoader::defaultV01Directory(),
                    \Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookDefinitionLoader::defaultPhase1Directory(),
                );
            },
        );
        $this->app->singleton(\Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookRuntimeRegistry::class);
        $this->app->singleton(\Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookEditorCatalog::class);
    }

    private function registerLegacyAliases(): void
    {
        $aliases = [
            'Omnichannel\\Addons\\ContentProjects\\Filament\\Resources\\TaskResource' =>
                \Omnichannel\Addons\AiPrompt\Filament\Resources\TaskResource::class,
            'Omnichannel\\Addons\\ContentProjects\\Filament\\Resources\\TaskResource\\Pages\\ListTasks' =>
                \Omnichannel\Addons\AiPrompt\Filament\Resources\TaskResource\Pages\ListTasks::class,
            'Omnichannel\\Addons\\ContentProjects\\Filament\\Resources\\TaskResource\\Pages\\CreateTask' =>
                \Omnichannel\Addons\AiPrompt\Filament\Resources\TaskResource\Pages\CreateTask::class,
            'Omnichannel\\Addons\\ContentProjects\\Filament\\Resources\\TaskResource\\Pages\\EditTask' =>
                \Omnichannel\Addons\AiPrompt\Filament\Resources\TaskResource\Pages\EditTask::class,
            'Omnichannel\\Addons\\ContentProjects\\Filament\\Resources\\TaskResource\\Pages\\EditTaskWorkflow' =>
                \Omnichannel\Addons\AiPrompt\Filament\Resources\TaskResource\Pages\EditTaskWorkflow::class,
            'Omnichannel\\Addons\\ContentProjects\\Filament\\Resources\\TaskResource\\Pages\\TaskWorkflowBuilder' =>
                \Omnichannel\Addons\AiPrompt\Filament\Resources\TaskResource\Pages\TaskWorkflowBuilder::class,
            'Omnichannel\\Addons\\ContentProjects\\Filament\\Resources\\TaskResource\\Pages\\Concerns\\InteractsWithTaskWorkflow' =>
                \Omnichannel\Addons\AiPrompt\Filament\Resources\TaskResource\Pages\Concerns\InteractsWithTaskWorkflow::class,
        ];

        foreach ($aliases as $legacy => $canonical) {
            if (! class_exists($legacy, false) && ! trait_exists($legacy, false)) {
                class_alias($canonical, $legacy);
            }
        }
    }

    private function registerSystemPorts(): void
    {
        if (! interface_exists(\App\System\Ai\Contracts\AiTextExecutionPort::class)) {
            return;
        }

        $this->app->bind(
            \App\System\Ai\Contracts\AiTextExecutionPort::class,
            \Omnichannel\Addons\AiPrompt\System\LegacyCanonicalAiTextExecutionPort::class,
        );
        $this->app->bind(
            \App\System\Workflow\Contracts\WorkflowRuntimePort::class,
            \Omnichannel\Addons\AiPrompt\System\LegacySeoTaskWorkflowRuntimePort::class,
        );
        $this->app->singleton(\Omnichannel\Addons\AiPrompt\System\ArticleContentGenerateCapabilityHandler::class);

        if (class_exists(\App\System\Capability\SystemCapabilityRegistry::class)) {
            /** @var \App\System\Capability\SystemCapabilityRegistry $registry */
            $registry = $this->app->make(\App\System\Capability\SystemCapabilityRegistry::class);
            $key = \Omnichannel\Addons\AiPrompt\System\ArticleContentGenerateCapabilityHandler::KEY;
            if (! $registry->has($key)) {
                $registry->register(new \App\System\Capability\SystemCapabilityDefinition(
                    key: $key,
                    owner: self::SLUG,
                    handler: \Omnichannel\Addons\AiPrompt\System\ArticleContentGenerateCapabilityHandler::class,
                    sideEffectFree: false,
                ));
            }
        }
    }

    public function boot(): void
    {
        // Ensure AI Center Blade/lang resolve even when seo-content-ai panel provider is skipped.
        $compatRoot = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'seo-content-ai-compat';
        $views = $compatRoot.DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'views';
        $lang = $compatRoot.DIRECTORY_SEPARATOR.'lang';
        if (is_dir($views)) {
            $this->loadViewsFrom($views, 'seo-content-ai');
        }
        if (is_dir($lang)) {
            $this->loadTranslationsFrom($lang, 'seo-content-ai');
        }

        $this->registerSeoApiErrorPresentation();

        if ($this->app->runningInConsole()) {
            $this->commands([
                \Omnichannel\Addons\AiPrompt\Console\DebugArticleGenerationCommand::class,
                \Omnichannel\Addons\AiPrompt\Console\RepairMultiplePassArticleCommand::class,
                \Omnichannel\Addons\AiPrompt\Console\ResetAiHistoryCommand::class,
                \Omnichannel\Addons\AiPrompt\Console\InstallDefaultSeedingCommentPromptCommand::class,
                \Omnichannel\Addons\AiPrompt\Console\DecisionCatalogDiagCommand::class,
            ]);
        }

        if ($this->app->bound(SettingsSectionRegistry::class)) {
            $this->app->make(SettingsSectionRegistry::class)
                ->register($this->app->make(AiCoreSettingsContributor::class));
        }

        if (class_exists(\Filament\Support\Facades\FilamentView::class)
            && class_exists(\Filament\View\PanelsRenderHook::class)
        ) {
            // Persistent capacity banner under the topbar (beside logo / above content).
            \Filament\Support\Facades\FilamentView::registerRenderHook(
                \Filament\View\PanelsRenderHook::TOPBAR_AFTER,
                function (): string {
                    try {
                        if (! auth()->check()) {
                            return '';
                        }
                        if (class_exists(\App\Core\Installation\InstallationStateManager::class)) {
                            $installer = app(\App\Core\Installation\InstallationStateManager::class);
                            if ($installer->isFreshUnlicensed()) {
                                return '';
                            }
                        }
                        $capacity = app(\Omnichannel\Addons\AiPrompt\Services\AiCapacityStatusService::class);
                        // Same authorization as API Connections — content_manager never sees this rail.
                        if (! $capacity->viewerMayInspectCapacity()) {
                            return '';
                        }
                        $status = $capacity->status();
                        if (! in_array($status['state'] ?? '', ['rescue', 'critical'], true)) {
                            return '';
                        }

                        return view('seo-content-ai::filament.components.ai-capacity-rail', [
                            'status' => $status,
                        ])->render();
                    } catch (\Throwable) {
                        return '';
                    }
                },
            );
        }
    }

    private function registerCapabilities(): void
    {
        if (! $this->app->bound(CapabilityRegistry::class)) {
            return;
        }

        /** @var CapabilityRegistry $caps */
        $caps = $this->app->make(CapabilityRegistry::class);
        foreach ($this->providedCapabilityIds() as $id) {
            if ($caps->has($id)) {
                continue;
            }
            $caps->register($id, new CapabilityMarker($id, self::SLUG), self::SLUG);
        }
    }

    /**
     * Map Laravel HTTP method mismatches on SEO AI APIs to structured error_details.
     * Does not change HTTP status (still 405).
     */
    private function registerSeoApiErrorPresentation(): void
    {
        $this->app->afterResolving(
            \Illuminate\Contracts\Debug\ExceptionHandler::class,
            function (object $handler): void {
                if (! method_exists($handler, 'renderable')) {
                    return;
                }

                $handler->renderable(function (
                    \Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException $exception,
                    $request,
                ) {
                    if (! is_object($request) || ! method_exists($request, 'is')) {
                        return null;
                    }
                    if (! $request->is('api/seo/prompt-hooks/*') && ! $request->is('api/seo/*')) {
                        return null;
                    }
                    if (! method_exists($request, 'expectsJson') || ! $request->expectsJson()) {
                        // Still return JSON for fetch() Accept: application/json clients.
                        $accept = method_exists($request, 'header') ? (string) $request->header('Accept', '') : '';
                        if (! str_contains($accept, 'application/json') && ! str_contains($accept, '*/*')) {
                            return null;
                        }
                    }

                    $hookKey = null;
                    $path = method_exists($request, 'path') ? (string) $request->path() : '';
                    if (preg_match('#api/seo/prompt-hooks/([^/]+)/execute#', $path, $m) === 1) {
                        $hookKey = rawurldecode($m[1]);
                    }

                    $presentation = (new \Omnichannel\Addons\AiPrompt\Services\AiErrorPresenter())
                        ->presentFromThrowable($exception, [
                            'hook_key' => $hookKey,
                        ]);

                    return response()->json([
                        'success' => false,
                        'error' => 'HTTP_METHOD_NOT_ALLOWED',
                        'message' => $presentation->message,
                        'error_details' => $presentation->toArray(),
                    ], 405);
                });
            },
        );
    }

    /** @return list<string> */
    private function providedCapabilityIds(): array
    {
        $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'addon.json';
        if (! is_file($path)) {
            return [];
        }

        $meta = json_decode((string) file_get_contents($path), true);
        if (! is_array($meta) || ! is_array($meta['provides'] ?? null)) {
            return [];
        }

        return array_values(array_filter(array_map('strval', $meta['provides'])));
    }
}

final class CapabilityMarker
{
    public function __construct(
        public readonly string $id,
        public readonly string $ownerSlug,
    ) {}
}
