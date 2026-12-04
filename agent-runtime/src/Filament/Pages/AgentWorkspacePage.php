<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Filament\Pages;

use Filament\Pages\Page;
use Omnichannel\Addons\AgentRuntime\Projects\SiteDirectory;
use Omnichannel\Addons\AgentRuntime\Workspace\AgentWorkspaceFactory;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;

/**
 * Agent Workspace: card library of business Agents on top of the shared
 * Agent Runtime. Gated by AGENT_WORKSPACE_ENABLED (default off).
 */
class AgentWorkspacePage extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-squares-2x2';

    protected static ?string $slug = 'agent-workspace';

    protected static ?int $navigationSort = 11;

    protected static string $view = 'agent-runtime::agent-workspace';

    public static function enabled(): bool
    {
        try {
            return (bool) config('agent-runtime.workspace.enabled', false);
        } catch (\Throwable) {
            return false;
        }
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::enabled() && static::canAccess();
    }

    public static function canAccess(): bool
    {
        if (! self::enabled() || auth()->user() === null) {
            return false;
        }

        return ! class_exists(SeoAccessControl::class) || SeoAccessControl::canAccessSeoPanel();
    }

    public static function getNavigationLabel(): string
    {
        return 'Agent Workspace';
    }

    public function getTitle(): string
    {
        return 'Agent Workspace';
    }

    public function getHeading(): string
    {
        return '';
    }

    /** @return array<string, mixed> */
    public function workspacePayload(): array
    {
        $user = auth()->user();
        $userId = $user ? (int) $user->id : null;
        $sites = app(SiteDirectory::class)->listActiveSites($userId);

        $currentSiteId = null;
        if (class_exists(\Omnichannel\Addons\Seo\Support\DomainContextResolver::class)) {
            try {
                $context = app(\Omnichannel\Addons\Seo\Support\DomainContextResolver::class)->current();
                if (! $context->isAllDomains && $context->siteId) {
                    $currentSiteId = (int) $context->siteId;
                }
            } catch (\Throwable) {
                $currentSiteId = null;
            }
        }

        $factory = app(AgentWorkspaceFactory::class);
        $showBacklog = class_exists(SeoAccessControl::class) && SeoAccessControl::canAccessManagerFeatures();

        return $factory->presenter()->payload($sites, $currentSiteId, $showBacklog, $showBacklog ? $factory->catalogCoverage() : []);
    }
}
