<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services;

use Omnichannel\Addons\AiPrompt\Models\ApiConnectionListRow;
use Omnichannel\Addons\SearchIntelligence\Services\DataForSeoConnectionService;
use Omnichannel\Addons\SearchIntelligence\Services\GoogleSearchConsoleConnectionService;
use Omnichannel\Addons\SearchIntelligence\Services\SeoSerpProviderConnectionService;
use App\Core\Sites\SiteAccess;
use App\Models\ApiConnection;
use App\Models\ExternalAgentConnection;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

final class ApiConnectionsListService
{
    public function __construct(
        private readonly GoogleSearchConsoleConnectionService $gscConnection,
        private readonly DataForSeoConnectionService $dataForSeo,
        private readonly SeoSerpProviderConnectionService $serpConnections,
        private readonly SeoExtendedProviderConnectionService $extendedConnections,
        private readonly AiConnectionInventoryService $aiInventory = new AiConnectionInventoryService(),
    ) {}

    /**
     * @return Collection<int, Model>
     */
    public function recordsForUser(int $userId): Collection
    {
        /** @var Collection<int, Model> $records */
        $records = new Collection();

        foreach ($this->aiInventory->configuredAiConnections($userId) as $connection) {
            // Ensure type filter/sort never treats AI rows as missing connection_type.
            if ($connection->getAttribute('connection_type') === null) {
                $connection->setAttribute(
                    'connection_type',
                    \Omnichannel\Addons\AiPrompt\Support\ApiConnectionProviders::connectionType((string) $connection->provider)->value,
                );
            }
            $records->push($connection);
        }

        foreach ($this->gscConnection->allForUser($userId) as $gscConnection) {
            $records->push(ApiConnectionListRow::fromGsc($gscConnection));
        }

        $dataForSeo = $this->dataForSeo->resolveForUser($userId);
        if ($dataForSeo !== null) {
            $records->push(ApiConnectionListRow::fromDataForSeo($dataForSeo));
        }

        foreach ($this->serpConnections->configuredForUser($userId) as $serpConnection) {
            $records->push(ApiConnectionListRow::fromSerpProvider($serpConnection));
        }

        foreach ($this->extendedConnections->configuredForUser($userId) as $extendedConnection) {
            $records->push(ApiConnectionListRow::fromExtendedProvider($extendedConnection));
        }

        foreach ($this->externalAgentConnectionsForUser($userId) as $externalAgent) {
            $records->push(ApiConnectionListRow::fromExternalAgent($externalAgent));
        }

        $drive = app(\Omnichannel\Addons\AiPrompt\Services\GoogleDrive\GoogleDriveConnectionService::class);
        foreach ($drive->allForUser($userId) as $driveConnection) {
            $records->push(ApiConnectionListRow::fromGoogleDrive($driveConnection));
        }

        return $records->sortBy(static fn (Model $row): string => (string) $row->getAttribute('name'))->values();
    }

    /**
     * @return \Illuminate\Support\Collection<int, ExternalAgentConnection>
     */
    private function externalAgentConnectionsForUser(int $userId): \Illuminate\Support\Collection
    {
        try {
            $connName = (new ExternalAgentConnection)->getConnectionName() ?? config('database.core_connection', 'mysql');
            if (! Schema::connection($connName)->hasTable('external_agent_connections')) {
                return collect();
            }
        } catch (\Throwable) {
            return collect();
        }

        $query = ExternalAgentConnection::query()->orderBy('name');
        if (! $this->aiInventory->viewerSeesWorkspaceInventory($userId)) {
            $user = $userId > 0 ? User::query()->find($userId) : null;
            $ownerId = app(SiteAccess::class)->accountSiteOwnerId($user, $userId);
            $query->where(function ($inner) use ($userId, $ownerId): void {
                $inner->where('user_id', $userId);
                if ($ownerId > 0) {
                    $inner->orWhere('account_owner_id', $ownerId);
                }
            });
        }

        return $query->get();
    }
}
