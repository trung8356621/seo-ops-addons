<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects;

use App\Core\Capability\CapabilityRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * Peer addon skeleton: registers capabilities into Client Core.
 * Implementation still migrating out of SeoContentAi legacy monolith.
 */
final class ContentProjectsServiceProvider extends ServiceProvider
{
    public const SLUG = 'content-projects';

    public function register(): void
    {
        $this->app->singleton(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningGscService::class);
        // Prepare Step 1.5: binding the readiness contract makes the Prepare gate evaluate Market Research
        // (blocking only in gate mode "enforce", see MarketResearchFeature).
        $this->app->bind(
            \Omnichannel\Addons\ContentProjects\Services\Planning\PlanningMarketResearchReadiness::class,
            \Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchReadiness::class,
        );
        $this->registerCapabilities();
        $this->registerWorkspaceCleanup();
        $this->registerLegacyAliases();
        $this->app->bind(
            \App\Api\ExternalAgent\Contracts\ExternalAgentObjectDataProvider::class,
            \Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentObjectDataService::class,
        );
        $this->app->bind(
            \App\Api\ExternalAgent\Contracts\ExternalAgentResultWriteProvider::class,
            \Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentResultWriteService::class,
        );
        if (interface_exists(\Omnichannel\Addons\AgentRuntime\Contracts\ApprovedAssessmentReader::class)) {
            // V0.4 feedback loop: approved Plan V2 assessments travel with the records the agent reads.
            $this->app->bind(\Omnichannel\Addons\AgentRuntime\Contracts\ApprovedAssessmentReader::class, \Omnichannel\Addons\ContentProjects\Services\PlanV2\PlanV2ApprovedAssessmentReader::class);
        }
        if (interface_exists(\Omnichannel\Addons\SearchFoundation\Contracts\GrowthScopeProvider::class)) {
            // V0.6 WP3: one Growth scope (quarantine-derived) for SEO Access reads, candidates and Plan V2 context.
            // Not a singleton: queue workers are long-lived and the per-instance memo must not outlive one operation.
            $this->app->bind(\Omnichannel\Addons\SearchFoundation\Contracts\GrowthScopeProvider::class, \Omnichannel\Addons\ContentProjects\Services\Foundation\GrowthScopeService::class);
        }
        if (interface_exists(\Omnichannel\Addons\SearchFoundation\Contracts\FoundationStructureGuard::class)) {
            // A Full Reset of the Topic structure asks here first: a confirmed Keyword Foundation is never reset silently.
            $this->app->bind(\Omnichannel\Addons\SearchFoundation\Contracts\FoundationStructureGuard::class, \Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationStructureGuardService::class);
        }
        if (interface_exists(\Omnichannel\Addons\SearchFoundation\Contracts\TopicTagProtection::class)) {
            // KF P3 / QĐ-6: Website Topics that carry Canonical Tags are protected from dissolve/merge/recluster.
            $this->app->bind(\Omnichannel\Addons\SearchFoundation\Contracts\TopicTagProtection::class, \Omnichannel\Addons\ContentProjects\Services\Foundation\RangeTagService::class);
        }
        if (interface_exists(\App\Api\ExternalAgent\Contracts\ExternalAgentManagerWorkflowProvider::class)) {
            $this->app->bind(
                \App\Api\ExternalAgent\Contracts\ExternalAgentManagerWorkflowProvider::class,
                \Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanningWorkflowProvider::class,
            );
        }
        if (interface_exists(\App\Api\ExternalAgent\Contracts\ExternalAgentManagerActionEffects::class)) {
            $this->app->bind(
                \App\Api\ExternalAgent\Contracts\ExternalAgentManagerActionEffects::class,
                \Omnichannel\Addons\ContentProjects\Services\AgentRun\ManagerActionEffects::class,
            );
        }
        if (interface_exists(\App\Api\ExternalAgent\Contracts\ExternalAgentRunPolicy::class)) {
            $this->app->bind(\App\Api\ExternalAgent\Contracts\ExternalAgentRunPolicy::class, \Omnichannel\Addons\ContentProjects\Services\AgentRun\AgentRunPolicy::class);
        }
        if (interface_exists(\App\Api\ExternalAgent\Contracts\ExternalAgentRunOperations::class)) {
            $this->app->bind(\App\Api\ExternalAgent\Contracts\ExternalAgentRunOperations::class, \Omnichannel\Addons\ContentProjects\Services\AgentRun\IdeaRunOperations::class);
        }
    }

    private function registerLegacyAliases(): void
    {
        $aliases = [
            'Omnichannel\\Addons\\ContentProjects\\Filament\\Resources\\TaskResource' =>
                'Omnichannel\\Addons\\AiPrompt\\Filament\\Resources\\TaskResource',
            'Omnichannel\\Addons\\ContentProjects\\Filament\\Resources\\TaskResource\\Pages\\ListTasks' =>
                'Omnichannel\\Addons\\AiPrompt\\Filament\\Resources\\TaskResource\\Pages\\ListTasks',
            'Omnichannel\\Addons\\ContentProjects\\Filament\\Resources\\TaskResource\\Pages\\CreateTask' =>
                'Omnichannel\\Addons\\AiPrompt\\Filament\\Resources\\TaskResource\\Pages\\CreateTask',
            'Omnichannel\\Addons\\ContentProjects\\Filament\\Resources\\TaskResource\\Pages\\EditTask' =>
                'Omnichannel\\Addons\\AiPrompt\\Filament\\Resources\\TaskResource\\Pages\\EditTask',
            'Omnichannel\\Addons\\ContentProjects\\Filament\\Resources\\TaskResource\\Pages\\EditTaskWorkflow' =>
                'Omnichannel\\Addons\\AiPrompt\\Filament\\Resources\\TaskResource\\Pages\\EditTaskWorkflow',
            'Omnichannel\\Addons\\ContentProjects\\Filament\\Resources\\TaskResource\\Pages\\TaskWorkflowBuilder' =>
                'Omnichannel\\Addons\\AiPrompt\\Filament\\Resources\\TaskResource\\Pages\\TaskWorkflowBuilder',
            'Omnichannel\\Addons\\ContentProjects\\Filament\\Resources\\TaskResource\\Pages\\Concerns\\InteractsWithTaskWorkflow' =>
                'Omnichannel\\Addons\\AiPrompt\\Filament\\Resources\\TaskResource\\Pages\\Concerns\\InteractsWithTaskWorkflow',
        ];

        foreach ($aliases as $legacy => $canonical) {
            if (! class_exists($legacy, false) && ! trait_exists($legacy, false) && (class_exists($canonical) || trait_exists($canonical))) {
                class_alias($canonical, $legacy);
            }
        }
    }

    public function boot(): void
    {
        if (class_exists(\Omnichannel\Addons\AgentRuntime\Integration\AgentOperationHandlerRegistry::class)) {
            $this->app->afterResolving(
                \Omnichannel\Addons\AgentRuntime\Integration\AgentOperationHandlerRegistry::class,
                static function (\Omnichannel\Addons\AgentRuntime\Integration\AgentOperationHandlerRegistry $registry, $app): void {
                    $register = static function (string $key, bool $compact = false) use ($registry, $app): void {
                        if ($registry->canDispatch($key)) {
                            return;
                        }
                        $registry->register($key, static function (array $payload) use ($app, $key, $compact): \Omnichannel\Addons\AgentRuntime\Response\AgentResponse {
                            $scope = $payload['scope'] ?? null;
                            $siteId = is_object($scope) && isset($scope->siteId) ? (int) $scope->siteId : 0;
                            if ($siteId <= 0) {
                                return new \Omnichannel\Addons\AgentRuntime\Response\AgentResponse(
                                    'Chọn website trước khi đọc Industry Context.',
                                    [],
                                    [],
                                    [],
                                    ['capability' => $key, 'available' => false],
                                );
                            }
                            $svc = $app->make(\Omnichannel\Addons\ContentProjects\Services\Foundation\IndustryContextNativeService::class);
                            $data = $key === 'industry.core' || $key === 'industry.core_small'
                                ? $svc->payloadForSite($siteId, $compact || $key === 'industry.core_small')
                                : (static function () use ($svc, $siteId, $key): array {
                                    $status = $svc->siteStatus($siteId);
                                    $k = (string) ($status['industry_context_key'] ?? '');
                                    if ($k === '') {
                                        return ['available' => false, 'reason' => 'unbound'];
                                    }
                                    $ws = $svc->getWorkspace($k);
                                    $branch = match ($key) {
                                        'industry.discovery' => 'discovery',
                                        'industry.breakout' => 'breakout',
                                        'industry.match' => 'match',
                                        default => 'core',
                                    };

                                    return [
                                        'available' => true,
                                        'industry_context_key' => $k,
                                        'branch' => $branch,
                                        'active' => $ws['branches'][$branch]['revisions'][0] ?? null,
                                    ];
                                })();

                            $label = (string) ($data['name'] ?? $data['industry_context_key'] ?? 'Industry Context');

                            return new \Omnichannel\Addons\AgentRuntime\Response\AgentResponse(
                                ($data['available'] ?? false) ? 'Industry Context: '.$label : 'Website chưa có Industry Context sẵn sàng.',
                                [],
                                [],
                                [['type' => 'industry_context', 'key' => $data['industry_context_key'] ?? null]],
                                ['capability' => $key] + $data,
                            );
                        });
                    };
                    $register('industry.core', false);
                    $register('industry.core_small', true);
                    $register('industry.discovery');
                    $register('industry.breakout');
                    $register('industry.match');
                },
            );
        }
    }

    private function registerWorkspaceCleanup(): void
    {
        $this->app->singleton(
            \Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\ContentProjectWorkspaceCleanupRegistry::class,
            function ($app) {
                return new \Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\ContentProjectWorkspaceCleanupRegistry([
                    $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\Cleaners\ExecutionWorkspaceCleaner::class),
                    $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\Cleaners\PromptWorkspaceCleaner::class),
                    $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\Cleaners\OutlineWorkspaceCleaner::class),
                    $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\Cleaners\RuntimeWorkspaceCleaner::class),
                    $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\Cleaners\LocalMediaWorkspaceCleaner::class),
                    $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\Cleaners\GalleryExecutionWorkspaceCleaner::class),
                    $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\Cleaners\EditorRevisionWorkspaceCleaner::class),
                    $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\Cleaners\PendingArtifactsWorkspaceCleaner::class),
                    $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\Cleaners\CacheLockWorkspaceCleaner::class),
                ]);
            },
        );
        $this->app->singleton(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\ContentProjectAiWorkspaceDestroyer::class);
        $this->app->singleton(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\ContentProjectWorkspaceArticleOwnershipGuard::class);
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
