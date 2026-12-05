<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Workspace;

use Omnichannel\Addons\AgentRuntime\Access\AgentWorkHistoryService;
use Omnichannel\Addons\AgentRuntime\Access\AgentWorkStatsService;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRegistry;
use Omnichannel\Addons\AgentRuntime\Catalog\AgentCapabilityCatalog;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;

/**
 * Wires the Workspace registry to the existing capability catalog and the
 * existing SEO panel permission predicates.
 */
final class AgentWorkspaceFactory
{
    private ?AgentDefinitionRegistry $registry = null;

    public function registry(): AgentDefinitionRegistry
    {
        if ($this->registry === null) {
            self::registerRuntimeCapabilities();
            $this->registry = new AgentDefinitionRegistry(
                AgentDefinitionRegistry::defaultPath(),
                static fn (string $key): bool => AgentCapabilityCatalog::known($key),
            );
        }

        return $this->registry;
    }

    public function availability(): AgentAvailabilityResolver
    {
        return new AgentAvailabilityResolver(
            static fn (string $permission): bool => self::allows($permission),
            static fn (string $key): bool => AgentCapabilityCatalog::known($key) && AgentCapabilityCatalog::isAvailable($key),
        );
    }

    public function presenter(): AgentWorkspacePresenter
    {
        return new AgentWorkspacePresenter($this->registry(), $this->availability());
    }

    /** @return array<string, mixed> */
    public function catalogCoverage(): array
    {
        $path = dirname(__DIR__, 2).'/resources/agent/workspace/catalog-coverage.json';
        $raw = is_file($path) ? file_get_contents($path) : false;
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /** Capabilities that the runtime registers lazily before routing. */
    public static function registerRuntimeCapabilities(): void
    {
        AgentWorkStatsService::registerCapability();
        AgentWorkHistoryService::registerCapability();
        BusinessCapabilityRegistry::registerCatalog();
    }

    public static function allows(string $permission): bool
    {
        if (! class_exists(SeoAccessControl::class)) {
            return false;
        }

        return match ($permission) {
            'seo_panel' => SeoAccessControl::canAccessSeoPanel(),
            'content_operations' => SeoAccessControl::canAccessContentOperations(),
            'manager' => SeoAccessControl::canAccessManagerFeatures(),
            'planner' => SeoAccessControl::canAccessPlannerFeatures(),
            'mutate' => SeoAccessControl::canMutateInSeoPanel(),
            'wordpress_sync' => SeoAccessControl::canSyncArticlesToWordPress(),
            'automation_view' => SeoAccessControl::canViewAutomationRules(),
            default => false,
        };
    }
}
