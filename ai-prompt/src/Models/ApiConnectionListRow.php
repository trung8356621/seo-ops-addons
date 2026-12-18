<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Models;

use App\Models\ExternalAgentConnection;
use Omnichannel\Addons\AiPrompt\Enums\ApiConnectionType;
use Omnichannel\Addons\AiPrompt\Support\ApiConnectionProviders;
use Omnichannel\Addons\SearchIntelligence\Models\SeoDataForSeoConnection;
use Omnichannel\Addons\SearchIntelligence\Models\SeoExtendedProviderConnection;
use Omnichannel\Addons\SearchIntelligence\Models\SeoGscMasterConnection;
use Omnichannel\Addons\SearchIntelligence\Models\SeoSerpProviderConnection;
use Omnichannel\Addons\SearchIntelligence\Services\GoogleSearchConsoleConnectionService;
use Omnichannel\Addons\SearchIntelligence\Services\SeoProviderRegistry;
use Omnichannel\Addons\SearchIntelligence\Support\SerpProviderKeys;
use Illuminate\Database\Eloquent\Model;

final class ApiConnectionListRow extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    public function getTable(): string
    {
        return 'api_connection_list_rows';
    }

    public static function extractGscId(string $rowId): ?int
    {
        if (! str_starts_with($rowId, 'gsc:')) {
            return null;
        }

        $id = (int) substr($rowId, 4);

        return $id > 0 ? $id : null;
    }

    public static function extractDfsId(string $rowId): ?int
    {
        if (! str_starts_with($rowId, 'dfs:')) {
            return null;
        }

        $id = (int) substr($rowId, 4);

        return $id > 0 ? $id : null;
    }

    public static function fromGsc(SeoGscMasterConnection $connection): self
    {
        $service = app(GoogleSearchConsoleConnectionService::class);
        $effectiveStatus = $service->resolveEffectiveStatus($connection);

        $row = new self;
        $row->forceFill([
            'id' => 'gsc:'.$connection->id,
            'name' => (string) ($connection->name ?: 'Google Search Console'),
            'provider' => ApiConnectionProviders::GOOGLE_SEARCH_CONSOLE,
            'connection_type' => ApiConnectionProviders::connectionType(ApiConnectionProviders::GOOGLE_SEARCH_CONSOLE)->value,
            'status' => $effectiveStatus,
        ]);
        $row->exists = true;

        return $row;
    }

    public static function fromDataForSeo(SeoDataForSeoConnection $connection): self
    {
        $row = new self;
        $row->forceFill([
            'id' => 'dfs:'.$connection->id,
            'name' => (string) ($connection->login ?: 'DataForSEO'),
            'provider' => ApiConnectionProviders::DATAFORSEO,
            'connection_type' => ApiConnectionProviders::connectionType(ApiConnectionProviders::DATAFORSEO)->value,
            'status' => (string) ($connection->status ?? 'not_configured'),
        ]);
        $row->exists = true;

        return $row;
    }

    public static function extractSerpId(string $rowId): ?int
    {
        if (! str_starts_with($rowId, 'serp:')) {
            return null;
        }

        $id = (int) substr($rowId, 5);

        return $id > 0 ? $id : null;
    }

    public static function fromSerpProvider(SeoSerpProviderConnection $connection): self
    {
        $row = new self;
        $row->forceFill([
            'id' => 'serp:'.$connection->id,
            'name' => (string) ($connection->name ?: SerpProviderKeys::label((string) $connection->provider)),
            'provider' => (string) $connection->provider,
            'connection_type' => ApiConnectionProviders::connectionType((string) $connection->provider)->value,
            'status' => (string) ($connection->status ?? 'not_configured'),
        ]);
        $row->exists = true;

        return $row;
    }

    public static function extractExtendedId(string $rowId): ?int
    {
        if (! str_starts_with($rowId, 'ext:')) {
            return null;
        }

        $id = (int) substr($rowId, 4);

        return $id > 0 ? $id : null;
    }

    public static function extractExternalAgentId(string $rowId): ?int
    {
        if (! str_starts_with($rowId, 'ext_agent:')) {
            return null;
        }

        $id = (int) substr($rowId, 10);

        return $id > 0 ? $id : null;
    }

    public static function extractGoogleDriveId(string $rowId): ?int
    {
        if (! str_starts_with($rowId, 'gdrive:')) {
            return null;
        }

        $id = (int) substr($rowId, 7);

        return $id > 0 ? $id : null;
    }

    public static function fromGoogleDrive(\Omnichannel\Addons\AiPrompt\Models\GoogleDriveConnection $connection): self
    {
        $row = new self;
        $row->forceFill([
            'id' => 'gdrive:'.$connection->id,
            'name' => (string) ($connection->name ?: 'Google Drive'),
            'provider' => ApiConnectionProviders::GOOGLE_DRIVE,
            'connection_type' => ApiConnectionType::Storage->value,
            'status' => app(\Omnichannel\Addons\AiPrompt\Services\GoogleDrive\GoogleDriveConnectionService::class)->uiStatus($connection),
        ]);
        $row->exists = true;

        return $row;
    }

    public static function fromExternalAgent(ExternalAgentConnection $connection): self
    {
        $row = new self;
        $row->forceFill([
            'id' => 'ext_agent:'.$connection->id,
            'name' => (string) $connection->name,
            'provider' => ApiConnectionProviders::EXTERNAL_AGENT_MCP,
            'connection_type' => ApiConnectionType::ExternalAgent->value,
            'status' => (string) ($connection->status ?: 'inactive'),
            'last_connected_at' => $connection->last_connected_at,
            'key_revoked_at' => $connection->key_revoked_at,
        ]);
        $row->exists = true;

        return $row;
    }

    public static function fromExtendedProvider(SeoExtendedProviderConnection $connection): self
    {
        $provider = (string) $connection->provider;
        $row = new self;
        $row->forceFill([
            'id' => 'ext:'.$connection->id,
            'name' => (string) ($connection->name ?: app(SeoProviderRegistry::class)->label($provider)),
            'provider' => $provider,
            'connection_type' => ApiConnectionProviders::connectionType($provider)->value,
            'status' => (string) ($connection->status ?? 'not_configured'),
        ]);
        $row->exists = true;

        return $row;
    }
}
