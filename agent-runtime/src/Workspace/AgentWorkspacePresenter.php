<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Workspace;

/**
 * Builds the server-rendered Agent Workspace payload. Pure: no AI call,
 * no retrieval, no per-agent query. Site-dependent availability
 * (needs_site) is finished in the browser when a site is chosen.
 */
final class AgentWorkspacePresenter
{
    public function __construct(
        private readonly AgentDefinitionRegistry $registry,
        private readonly AgentAvailabilityResolver $availability,
    ) {}

    /**
     * @param  list<array{id: int, domain: string}>  $sites
     * @return array<string, mixed>
     */
    public function payload(array $sites, ?int $currentSiteId, bool $showInternalBacklog, array $catalogSummary = []): array
    {
        $agents = [];
        foreach ($this->registry->all() as $agent) {
            $row = $agent->toArray();
            $row['availability'] = $this->availability->resolve($agent, null);
            $agents[] = $row;
        }
        $siteIds = array_map(static fn (array $site): int => (int) $site['id'], $sites);

        return [
            'version' => $this->registry->version(),
            'categories' => $this->registry->categories(),
            'agents' => $agents,
            'sites' => array_values(array_map(
                static fn (array $site): array => ['id' => (int) $site['id'], 'domain' => (string) $site['domain']],
                $sites,
            )),
            'current_site_id' => $currentSiteId !== null && in_array($currentSiteId, $siteIds, true) ? $currentSiteId : null,
            'internal_backlog' => $showInternalBacklog ? $catalogSummary : null,
        ];
    }
}
