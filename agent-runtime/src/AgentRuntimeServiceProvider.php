<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime;

use App\Core\Capability\CapabilityRegistry;
use App\Core\Settings\SettingsSectionRegistry;
use Illuminate\Support\ServiceProvider;
use Omnichannel\Addons\AgentRuntime\Answer\AiSettingsAnswerModelGateway;
use Omnichannel\Addons\AgentRuntime\Answer\AnswerModelGateway;
use Omnichannel\Addons\AgentRuntime\Decision\AiSettingsDecisionModelGateway;
use Omnichannel\Addons\AgentRuntime\Decision\DecisionModelGateway;
use Omnichannel\Addons\AgentRuntime\Routing\LocalAgentToolRouter;
use Omnichannel\Addons\AgentRuntime\Settings\SemanticRoutingSettingsSectionContributor;
use Omnichannel\Addons\AgentRuntime\Routing\SemanticToolIntentMatcher;
use Omnichannel\Addons\AgentRuntime\Routing\SemanticWeightedClient;
use Omnichannel\Addons\AgentRuntime\Routing\ToolIntentMatcher;
use Omnichannel\Addons\AgentRuntime\Routing\WeightedRouteEvaluator;
use Omnichannel\Addons\AgentRuntime\Routing\SemanticRoutingConfig;
use Omnichannel\Addons\AgentRuntime\Integration\AgentIntegrationRegistry;
use Omnichannel\Addons\AgentRuntime\Projects\EloquentSiteDirectory;
use Omnichannel\Addons\AgentRuntime\Projects\SiteDirectory;
use Omnichannel\Addons\AgentRuntime\Retrieval\ConfigSeoAccessCredential;
use Omnichannel\Addons\AgentRuntime\Retrieval\LaravelSeoAccessTransport;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalPlanner;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessCredential;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessTransport;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessUrlPolicy;
use Omnichannel\Addons\AiPrompt\Contracts\AnswerTextCompletion;
use Omnichannel\Addons\AiPrompt\Contracts\DecisionModelCompletion;
use Omnichannel\Addons\AiPrompt\Contracts\DecisionModelSource;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Omnichannel\Addons\AgentRuntime\Console\RunRoutingCasesCommand;
use Omnichannel\Addons\AgentRuntime\Access\AgentActorAccessResolver;
use Omnichannel\Addons\AgentRuntime\Access\AgentWorkHistoryReader;
use Omnichannel\Addons\AgentRuntime\Access\AgentWorkHistoryService;
use Omnichannel\Addons\AgentRuntime\Access\AgentWorkStatsReader;
use Omnichannel\Addons\AgentRuntime\Access\AgentWorkStatsService;
use Omnichannel\Addons\AgentRuntime\Access\EloquentAgentWorkHistoryReader;
use Omnichannel\Addons\AgentRuntime\Access\EloquentAgentWorkStatsReader;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRegistry;
use Omnichannel\Addons\AgentRuntime\Integration\AgentOperationHandlerRegistry;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponse;
use Omnichannel\Addons\AgentRuntime\Integration\SeoOpsAgentIntegration;
use Omnichannel\Addons\AgentRuntime\StructuredRag\EvidenceContextBuilder;
use Omnichannel\Addons\AgentRuntime\StructuredRag\StructuredRetrievalPlanner;

final class AgentRuntimeServiceProvider extends ServiceProvider
{
    public const SLUG = 'agent-runtime';

    public function register(): void
    {
        SeoOpsAgentIntegration::registerCapabilities();
        $this->mergeConfigFrom(dirname(__DIR__).'/config/agent-runtime.php', 'agent-runtime');
        $this->mergeConfigFrom(dirname(__DIR__).'/config/agent-runtime-structured-rag.php', 'agent-runtime-structured-rag');
        $this->app->singleton(SiteDirectory::class, EloquentSiteDirectory::class);
        $this->app->singleton(SeoAccessCredential::class, ConfigSeoAccessCredential::class);
        $this->app->singleton(SeoAccessTransport::class, LaravelSeoAccessTransport::class);
        $this->app->singleton(SeoAccessUrlPolicy::class);
        $this->app->singleton(RetrievalPlanner::class, static function (): RetrievalPlanner {
            $threshold = config('agent-runtime.need_threshold', RetrievalPlanner::DEFAULT_NEED_THRESHOLD);

            return new RetrievalPlanner(is_numeric($threshold) ? (float) $threshold : RetrievalPlanner::DEFAULT_NEED_THRESHOLD);
        });
        $this->app->singleton(SeoAccessExecutor::class, static function ($app): SeoAccessExecutor {
            $base = config('agent-runtime.seo_access_base_url');
            if (! is_string($base) || trim($base) === '') {
                $base = (string) config('app.url');
            }

            return new SeoAccessExecutor(
                $app->make(SeoAccessTransport::class),
                $app->make(SeoAccessCredential::class),
                $app->make(SeoAccessUrlPolicy::class),
                $base,
                $app->bound(\Omnichannel\Addons\AgentRuntime\Navigation\AgentInternalLinkResolver::class)
                    ? new \Omnichannel\Addons\AgentRuntime\Retrieval\AgentEvidenceLinkEnricher(
                        $app->make(\Omnichannel\Addons\AgentRuntime\Navigation\AgentInternalLinkResolver::class),
                    )
                    : null,
            );
        });
        $this->app->singleton(RetrievalExecutor::class);
        $this->app->singleton(\Omnichannel\Addons\AgentRuntime\Model\AssumedModelResolver::class, \Omnichannel\Addons\AgentRuntime\Model\AiSettingsAssumedModelResolver::class);
        $this->app->singleton(DecisionModelGateway::class, static function ($app): DecisionModelGateway {
            $max = (int) config('agent-runtime.decision_max_output_tokens', 800);

            return new AiSettingsDecisionModelGateway(
                $app->make(DecisionModelSource::class),
                $app->make(DecisionModelCompletion::class),
                $max > 0 ? $max : 800,
            );
        });
        $this->app->singleton(ToolIntentMatcher::class, SemanticToolIntentMatcher::class);
        $this->app->singleton(WeightedRouteEvaluator::class, SemanticWeightedClient::class);
        $this->app->singleton(AgentIntegrationRegistry::class, static fn (): AgentIntegrationRegistry => SemanticRoutingConfig::builtInRegistry());
        $this->app->singleton(AgentOperationHandlerRegistry::class);
        $this->app->singleton(AgentActorAccessResolver::class);
        $this->app->singleton(AgentWorkStatsReader::class, EloquentAgentWorkStatsReader::class);
        $this->app->singleton(AgentWorkStatsService::class);
        $this->app->singleton(AgentWorkHistoryReader::class, EloquentAgentWorkHistoryReader::class);
        $this->app->singleton(AgentWorkHistoryService::class);
        $this->app->afterResolving(AgentOperationHandlerRegistry::class, static function (AgentOperationHandlerRegistry $registry, $app): void {
            BusinessCapabilityRegistry::registerHandlers($registry, $app);
        });
        $this->app->afterResolving(AgentOperationHandlerRegistry::class, static function (AgentOperationHandlerRegistry $registry, $app): void {
            AgentWorkStatsService::registerCapability();
            AgentWorkHistoryService::registerCapability();
            if (! $registry->canDispatch('work.history')) {
                $registry->register('work.history', static function (array $payload) use ($app): AgentResponse {
                    $context = $app->make(AgentActorAccessResolver::class)->forUserId((int) ($payload['user_id'] ?? 0));

                    return $app->make(AgentWorkHistoryService::class)->answer($context, (string) ($payload['message'] ?? ''));
                });
            }
            if ($registry->canDispatch('work.stats')) {
                return;
            }
            $registry->register('work.stats', static function (array $payload) use ($app): AgentResponse {
                $context = $app->make(AgentActorAccessResolver::class)->forUserId((int) ($payload['user_id'] ?? 0));

                return $app->make(AgentWorkStatsService::class)->answer($context, (string) ($payload['message'] ?? ''));
            });
        });
        $this->app->singleton(SemanticRoutingConfig::class, static fn ($app): SemanticRoutingConfig => new SemanticRoutingConfig(null, $app->make(AgentIntegrationRegistry::class)));
        $this->app->singleton(LocalAgentToolRouter::class, static fn ($app): LocalAgentToolRouter => new LocalAgentToolRouter(
            $app->make(WeightedRouteEvaluator::class),
            $app->make(SemanticRoutingConfig::class),
            new \Omnichannel\Addons\AgentRuntime\Routing\CatalogToolRouteAuthority(),
            \Omnichannel\Addons\AgentRuntime\Routing\SkillRetrievalRuntime::build(
                $app->make(WeightedRouteEvaluator::class),
                (array) config('agent-runtime.skill_retrieval', []),
            ),
        ));
        // Structural read-only boundary: natural-language turns dispatch only catalog-declared read capabilities.
        $this->app->singleton(\Omnichannel\Addons\AgentRuntime\Catalog\Skill\ReadOnlyExecutionBoundary::class, static fn (): \Omnichannel\Addons\AgentRuntime\Catalog\Skill\ReadOnlyExecutionBoundary => \Omnichannel\Addons\AgentRuntime\Routing\SkillRetrievalRuntime::readOnlyBoundary());
        $this->app->singleton(StructuredRetrievalPlanner::class, static fn (): StructuredRetrievalPlanner => new StructuredRetrievalPlanner(
            maxCapabilities: max(1, (int) config('agent-runtime.structured_rag.max_capabilities', 5)),
        ));
        $this->app->singleton(EvidenceContextBuilder::class, static fn (): EvidenceContextBuilder => new EvidenceContextBuilder(
            maxSources: max(1, (int) config('agent-runtime.structured_rag.max_sources', 5)),
            maxRecordsPerList: max(1, (int) config('agent-runtime.structured_rag.max_records_per_list', 25)),
            maxEvidenceBytes: max(4096, (int) config('agent-runtime.structured_rag.max_evidence_bytes', 120000)),
        ));
        $this->app->singleton(\Omnichannel\Addons\AgentRuntime\StructuredRag\DatasetPackageWriter::class, static fn (): \Omnichannel\Addons\AgentRuntime\StructuredRag\DatasetPackageWriter => new \Omnichannel\Addons\AgentRuntime\StructuredRag\DatasetPackageWriter(
            ttlSeconds: max(60, (int) config('agent-runtime.structured_rag.dataset_ttl_seconds', 3600)),
            maxRows: max(1, (int) config('agent-runtime.structured_rag.dataset_max_rows', 250)),
            maxBytes: max(1024, (int) config('agent-runtime.structured_rag.dataset_max_bytes', 5242880)),
        ));
        // Internal Agent on Structured RAG V2.5.1: mode is read from config on every turn (default off).
        $this->app->bind(\Omnichannel\Addons\AgentRuntime\Runtime\StructuredRagTurnAdapter::class, static fn ($app): \Omnichannel\Addons\AgentRuntime\Runtime\StructuredRagTurnAdapter => new \Omnichannel\Addons\AgentRuntime\Runtime\StructuredRagTurnAdapter(
            $app->make(\Omnichannel\Addons\AgentRuntime\StructuredRag\StructuredRagPipeline::class),
        ));
        $this->app->singleton(AnswerModelGateway::class, static function ($app): AnswerModelGateway {
            $max = (int) config('agent-runtime.answer_max_output_tokens', 2048);

            return new AiSettingsAnswerModelGateway(
                $app->make(AnswerTextCompletion::class),
                $max > 0 ? $max : 2048,
            );
        });
        if (interface_exists(\App\Api\ExternalAgent\Contracts\ExternalAgentSeoAnalysisProvider::class)) {
            $this->app->bind(
                \App\Api\ExternalAgent\Contracts\ExternalAgentSeoAnalysisProvider::class,
                \Omnichannel\Addons\AgentRuntime\ExternalAgent\ExternalAgentSeoAnalysisService::class,
            );
        }
        if (interface_exists(\App\Api\ExternalAgent\Contracts\ExternalAgentIntentRouteProvider::class)) {
            // R-1: seo.intent_route (Routing -> Implicit Skill -> Context, no model) on the same service.
            $this->app->bind(
                \App\Api\ExternalAgent\Contracts\ExternalAgentIntentRouteProvider::class,
                \Omnichannel\Addons\AgentRuntime\ExternalAgent\ExternalAgentSeoAnalysisService::class,
            );
        }
        $this->registerCapabilities();
        $this->app->singleton(SemanticRoutingSettingsSectionContributor::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(dirname(__DIR__).'/resources/views', 'agent-runtime');
        $this->loadMigrationsFrom(dirname(__DIR__).'/database/migrations');
        $this->registerQaRateLimiter();
        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(dirname(__DIR__).'/routes/web.php');
            $this->loadRoutesFrom(dirname(__DIR__).'/routes/api-qa.php');
        }
        $this->registerGlobalHeaderLauncherHook();
        $this->registerGlobalDrawerHook();
        $this->registerSettingsSection();
        if ($this->app->runningInConsole()) {
            $this->commands([RunRoutingCasesCommand::class]);
        }
    }

    private function registerQaRateLimiter(): void
    {
        RateLimiter::for('agent-qa', static function (Request $request): Limit {
            $perMinute = max(1, (int) config('agent-runtime.qa_api.rate_limit_per_minute', 30));
            $tokenHash = hash('sha256', (string) $request->bearerToken());

            return Limit::perMinute($perMinute)->by('agent-qa:'.$tokenHash.':'.$request->ip());
        });
    }

    private function registerSettingsSection(): void
    {
        if (! $this->app->bound(SettingsSectionRegistry::class)) {
            return;
        }

        $settings = $this->app->make(SettingsSectionRegistry::class);
        if ($settings->hasContributor('agent-runtime')) {
            return;
        }

        $settings->register($this->app->make(SemanticRoutingSettingsSectionContributor::class));
    }

    private function registerGlobalHeaderLauncherHook(): void
    {
        if (! class_exists(FilamentView::class) || ! class_exists(PanelsRenderHook::class)) {
            return;
        }

        FilamentView::registerRenderHook(
            PanelsRenderHook::USER_MENU_BEFORE,
            static function (): HtmlString {
                if (! auth()->check()) {
                    return new HtmlString('');
                }

                try {
                    $panelId = Filament::getCurrentPanel()?->getId();
                } catch (\Throwable) {
                    return new HtmlString('');
                }

                if (! is_string($panelId) || ! in_array($panelId, ['admin', 'seo', 'seo-main', 'seeding'], true)) {
                    return new HtmlString('');
                }

                return new HtmlString(
                    view('agent-runtime::filament.hooks.agent-launcher')->render()
                );
            },
        );
    }

    private function registerGlobalDrawerHook(): void
    {
        if (! class_exists(FilamentView::class) || ! class_exists(PanelsRenderHook::class)) {
            return;
        }

        FilamentView::registerRenderHook(
            PanelsRenderHook::BODY_END,
            static function (): HtmlString {
                if (! auth()->check()) {
                    return new HtmlString('');
                }

                try {
                    $panelId = Filament::getCurrentPanel()?->getId();
                } catch (\Throwable) {
                    return new HtmlString('');
                }

                if (! is_string($panelId) || ! in_array($panelId, ['admin', 'seo', 'seo-main', 'seeding'], true)) {
                    return new HtmlString('');
                }

                return new HtmlString(
                    view('agent-runtime::filament.hooks.agent-drawer')->render()
                );
            },
        );
    }

    private function registerCapabilities(): void
    {
        if (! $this->app->bound(CapabilityRegistry::class)) {
            return;
        }

        /** @var CapabilityRegistry $caps */
        $caps = $this->app->make(CapabilityRegistry::class);
        if ($caps->has('agent.runtime')) {
            return;
        }
        $caps->register('agent.runtime', new CapabilityMarker('agent.runtime', self::SLUG), self::SLUG);
    }
}

final class CapabilityMarker
{
    public function __construct(
        public readonly string $id,
        public readonly string $ownerSlug,
    ) {}
}
