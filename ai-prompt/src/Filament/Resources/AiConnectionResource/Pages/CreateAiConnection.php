<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Filament\Resources\AiConnectionResource\Pages;

use Omnichannel\Addons\AiPrompt\Filament\Resources\AiConnectionResource;
use Omnichannel\Addons\Seo\Filament\Resources\Pages\SeoCreateRecord;
use Omnichannel\Addons\AiPrompt\Services\AiModelCatalogFreshnessService;
use Omnichannel\Addons\AiPrompt\Services\AiModelRouterService;
use Omnichannel\Addons\SearchIntelligence\Services\DataForSeoConnectionService;
use Omnichannel\Addons\SearchIntelligence\Services\GoogleSearchConsoleConnectionService;
use Omnichannel\Addons\AiPrompt\Support\ApiConnectionProviders;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use Omnichannel\Addons\AiPrompt\Services\SeoExtendedProviderConnectionService;
use Omnichannel\Addons\SearchIntelligence\Services\SeoSerpProviderConnectionService;
use Omnichannel\Addons\Seo\Support\SeoConnectionContext;
use Omnichannel\Addons\SearchIntelligence\Support\SerpProviderKeys;
use Omnichannel\Addons\SearchIntelligence\Services\SeoProviderRegistry;
use Filament\Notifications\Notification;

class CreateAiConnection extends SeoCreateRecord
{
    protected static string $resource = AiConnectionResource::class;

    protected static string $view = 'seo-content-ai::filament.pages.seo-settings-ai-form';

    private ?bool $pendingManualFreeOnly = null;

    public function getTitle(): string
    {
        return __('seo-content-ai::filament.api_connections.add_connection');
    }

    public function create(bool $another = false): void
    {
        $this->authorizeAccess();
        $this->callHook('beforeValidate');
        $data = $this->form->getState();
        $this->callHook('afterValidate');

        $provider = (string) ($data['provider'] ?? '');

        if ($provider === ApiConnectionProviders::GOOGLE_SEARCH_CONSOLE) {
            $this->createGscConnection($data);

            return;
        }

        if ($provider === ApiConnectionProviders::DATAFORSEO) {
            $this->createDataForSeoConnection($data);

            return;
        }

        if (ApiConnectionProviders::isSerpProvider($provider)) {
            $this->createSerpProviderConnection($provider, $data);

            return;
        }

        if (ApiConnectionProviders::isExtendedProvider($provider)) {
            $this->createExtendedProviderConnection($provider, $data);

            return;
        }

        if (ApiConnectionProviders::isExternalAgent($provider)) {
            $this->createExternalAgentConnection($data);

            return;
        }

        if (ApiConnectionProviders::isCustomFormMode($provider)) {
            $this->createCustomOpenAiConnection($data, $another);

            return;
        }

        if (! ApiConnectionProviders::isAi($provider)) {
            Notification::make()
                ->title(__('seo-content-ai::filament.api_connections.unsupported_provider'))
                ->danger()
                ->send();

            return;
        }

        $this->callHook('beforeCreate');
        $data = $this->mutateFormDataBeforeCreate($data);
        $this->record = $this->handleRecordCreation($data);
        $this->form->model($this->getRecord())->saveRelationships();
        $this->callHook('afterCreate');
        $this->afterCreate();

        Notification::make()
            ->success()
            ->title(__('filament-panels::resources/pages/create-record.notifications.created.title'))
            ->send();

        if ($another) {
            $this->form->fill();
            $this->redirect(static::getResource()::getUrl('create'));

            return;
        }

        $this->redirect($this->getRedirectUrl());
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $provider = (string) ($data['provider'] ?? '');
        $data['user_id'] = auth()->id();
        $data['is_global'] = $data['is_global'] ?? false;
        // Live omi_client.api_connections has no default_model / connection_type columns.
        $schema = \Illuminate\Support\Facades\Schema::connection(
            (string) ((new \App\Models\ApiConnection)->getConnectionName() ?? config('database.core_connection', 'mysql')),
        );
        if ($schema->hasColumn('api_connections', 'default_model')) {
            $data['default_model'] = $data['default_model'] ?? null;
        } else {
            unset($data['default_model']);
        }
        if ($schema->hasColumn('api_connections', 'connection_type')) {
            $data['connection_type'] = ApiConnectionProviders::connectionType($provider)->value;
        } else {
            unset($data['connection_type']);
        }
        if (ApiConnectionProviders::isAi($provider)) {
            $data['metadata'] = app(\Omnichannel\Addons\AiPrompt\Services\ProviderTemplates\ProviderConnectionResolver::class)
                ->sanitizeSubmittedMetadata((int) auth()->id(), $provider, is_array($data['metadata'] ?? null) ? $data['metadata'] : []);
            $this->pendingManualFreeOnly = array_key_exists('paid_locked', $data)
                ? (bool) $data['paid_locked']
                : null;
            unset($data['paid_locked']);
        }

        return $data;
    }

    protected function afterCreate(): void
    {
        if ($this->record instanceof \App\Models\ApiConnection
            && ApiConnectionProviders::isAi((string) $this->record->provider)
            && $this->pendingManualFreeOnly === true) {
            app(\Omnichannel\Addons\AiPrompt\Services\SetAiConnectionFreeOnly::class)
                ->handle($this->record, true);
            $this->pendingManualFreeOnly = null;
            $this->record->refresh();
        }

        app(AiModelCatalogFreshnessService::class)->requestRefresh(
            $this->record,
            (int) auth()->id(),
            forced: true,
            blocking: true,
            respectForcedDebounce: false,
        );
        if ($this->record instanceof \App\Models\ApiConnection && ApiConnectionProviders::isAi((string) $this->record->provider)) {
            app(\Omnichannel\Addons\AiPrompt\Services\AiModelPriorityService::class)
                ->assignBottomProviderPriority((int) auth()->id(), $this->record);
            app(\Omnichannel\Addons\AiPrompt\Services\AiConnectionInventoryService::class)->forgetCache();
            try {
                app(\Omnichannel\Addons\AiPrompt\Services\AiModelPrimaryTypeClassifier::class)
                    ->classifyForUser((int) auth()->id());
            } catch (\Throwable) {
            }
            try {
                app(\Omnichannel\Addons\AiPrompt\Services\AiRecommendedModelMapper::class)
                    ->mapForUser((int) auth()->id());
            } catch (\Throwable) {
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createExternalAgentConnection(array $data): void
    {
        if (! SeoAccessControl::canMutateInSeoPanel()) {
            $this->denyMutation();

            return;
        }

        $user = auth()->user();
        $userId = $user instanceof \App\Models\User ? (int) $user->id : null;
        $ownerId = $user instanceof \App\Models\User
            ? app(\App\Core\Sites\SiteAccess::class)->accountSiteOwnerId($user)
            : null;
        $siteId = isset($data['external_agent_site_id']) && is_numeric($data['external_agent_site_id'])
            ? (int) $data['external_agent_site_id']
            : null;

        try {
            $manager = app(\App\Api\ExternalAgent\ExternalAgentConnectionManager::class);
            if ((string) ($data['external_agent_audience'] ?? 'external') === 'desktop_manager' && $userId !== null) {
                // Native Desktop Manager: read-only, Manager-or-above creator, include/exclude site rule.
                $siteMode = (string) ($data['external_agent_site_mode'] ?? 'exclude') === 'include' ? 'include' : 'exclude';
                $created = $manager->createDesktopManager(
                    name: (string) ($data['name'] ?? 'Desktop Manager'),
                    userId: $userId,
                    siteMode: $siteMode,
                    excludedSiteIds: array_values(array_map('intval', (array) ($data['external_agent_excluded_site_ids'] ?? []))),
                    siteId: $siteMode === 'include' ? $siteId : null,
                );
                if ((string) ($data['external_agent_status'] ?? 'active') !== 'active') {
                    $created['connection'] = $manager->setActive($created['connection'], false);
                }
            } else {
                $created = $manager->create(
                    name: (string) ($data['name'] ?? 'External Agent'),
                    scopes: $data['external_agent_scopes'] ?? \App\Api\ExternalAgent\ExternalAgentScopeCatalog::defaultScopes(),
                    userId: $userId,
                    accountOwnerId: $ownerId,
                    siteId: $siteId,
                    active: (string) ($data['external_agent_status'] ?? 'active') === 'active',
                );
            }
        } catch (\InvalidArgumentException $e) {
            Notification::make()
                ->title($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        $connection = $created['connection'];
        session()->flash('external_agent_revealed_id', (int) $connection->id);
        session()->flash('external_agent_revealed_key', $created['raw_key']);

        Notification::make()
            ->title(__('seo-content-ai::filament.api_connections.external_agent_created'))
            ->success()
            ->send();

        $this->redirect(AiConnectionResource::getUrl('edit-external-agent', [
            'record' => $connection->id,
        ]));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createGscConnection(array $data): void
    {
        if (! SeoAccessControl::canMutateInSeoPanel()) {
            $this->denyMutation();

            return;
        }

        $gsc = app(GoogleSearchConsoleConnectionService::class);
        $existing = $gsc->resolveForUser((int) auth()->id());
        if ($existing !== null) {
            Notification::make()
                ->title(__('seo-content-ai::filament.api_connections.gsc_already_exists'))
                ->warning()
                ->send();
            $this->redirect($this->gscEditUrl((int) $existing->id));

            return;
        }

        $connection = $gsc->createForUser((int) auth()->id(), [
            'name' => $data['name'] ?? 'Google Search Console',
            'oauth_client_id' => trim((string) ($data['gsc_oauth_client_id'] ?? '')),
            'oauth_client_secret' => trim((string) ($data['gsc_oauth_client_secret'] ?? '')),
        ]);

        Notification::make()
            ->title(__('seo-content-ai::filament.api_connections.gsc_saved'))
            ->success()
            ->send();

        $this->redirect($this->gscEditUrl((int) $connection->id));
    }

    private function gscEditUrl(int $recordId): string
    {
        return AiConnectionResource::gscEditUrl($recordId);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createDataForSeoConnection(array $data): void
    {
        if (! SeoAccessControl::canMutateInSeoPanel()) {
            $this->denyMutation();

            return;
        }

        $service = app(DataForSeoConnectionService::class);
        if ($service->resolveForUser((int) auth()->id()) !== null) {
            Notification::make()
                ->title(__('seo-content-ai::filament.api_connections.dataforseo_already_exists'))
                ->warning()
                ->send();
            $this->redirect(EditDataForSeoApiConnection::getUrl(
                parameters: SeoConnectionContext::mergePanelRouteParameters(),
                panel: 'seo',
            ));

            return;
        }

        $service->saveForUser((int) auth()->id(), [
            'login' => $data['dataforseo_login'] ?? $data['name'] ?? '',
            'password' => $data['dataforseo_password'] ?? null,
            'default_location' => $data['dataforseo_location'] ?? null,
            'default_language' => $data['dataforseo_language'] ?? null,
        ]);

        Notification::make()
            ->title(__('seo-content-ai::filament.api_connections.dataforseo_saved'))
            ->success()
            ->send();

        $this->redirect(AiConnectionResource::getUrl('index'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createSerpProviderConnection(string $provider, array $data): void
    {
        if (! SeoAccessControl::canMutateInSeoPanel()) {
            $this->denyMutation();

            return;
        }

        $service = app(SeoSerpProviderConnectionService::class);
        if ($service->resolveForUser((int) auth()->id(), $provider)?->isConfigured() === true) {
            Notification::make()
                ->title(__('seo-content-ai::filament.api_connections.serp_already_exists', [
                    'provider' => SerpProviderKeys::label($provider),
                ]))
                ->warning()
                ->send();
            $this->redirect(AiConnectionResource::getUrl('edit-serp', ['provider' => $provider]));

            return;
        }

        $service->saveForUser((int) auth()->id(), $provider, [
            'name' => $data['name'] ?? SerpProviderKeys::label($provider),
            'api_key' => $data['serp_api_key'] ?? null,
            'status' => $data['serp_status'] ?? 'inactive',
            'default_country' => $data['serp_default_country'] ?? null,
            'default_language' => $data['serp_default_language'] ?? null,
            'default_location' => $data['serp_default_location'] ?? null,
            'default_device' => $data['serp_default_device'] ?? 'desktop',
            'result_depth' => $data['serp_result_depth'] ?? 100,
        ]);

        Notification::make()
            ->title(__('seo-content-ai::filament.api_connections.serp_saved'))
            ->success()
            ->send();

        $this->redirect(AiConnectionResource::getUrl('index'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createExtendedProviderConnection(string $provider, array $data): void
    {
        if (! SeoAccessControl::canMutateInSeoPanel()) {
            $this->denyMutation();

            return;
        }

        $service = app(SeoExtendedProviderConnectionService::class);
        $registry = app(SeoProviderRegistry::class);
        if ($service->resolveForUser((int) auth()->id(), $provider)?->isConfigured() === true) {
            Notification::make()
                ->title(__('seo-content-ai::filament.api_connections.extended_already_exists', [
                    'provider' => $registry->label($provider),
                ]))
                ->warning()
                ->send();
            $this->redirect(AiConnectionResource::getUrl('edit-extended', ['provider' => $provider]));

            return;
        }

        $service->saveForUser((int) auth()->id(), $provider, [
            'name' => $data['name'] ?? $registry->label($provider),
            'api_key' => $data['extended_api_key'] ?? null,
            'status' => $data['extended_status'] ?? 'inactive',
        ]);

        Notification::make()
            ->title(__('seo-content-ai::filament.api_connections.extended_saved'))
            ->success()
            ->send();

        $this->redirect(AiConnectionResource::getUrl('index'));
    }

    private function denyMutation(): void
    {
        Notification::make()
            ->title(__('seo-content-ai::filament.keyword.workspace_save_denied'))
            ->danger()
            ->send();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createCustomOpenAiConnection(array $data, bool $another = false): void
    {
        $userId = (int) auth()->id();
        $custom = is_array($data['custom_provider'] ?? null) ? $data['custom_provider'] : [];
        $factory = app(\Omnichannel\Addons\AiPrompt\Services\ProviderTemplates\AiProviderCustomFormFactory::class);
        $store = app(\Omnichannel\Addons\AiPrompt\Services\ProviderTemplates\AiProviderTemplateStore::class);

        try {
            $template = $factory->buildFromForm($custom);
            $factory->assertProviderKeyAvailable($userId, $template->providerKey);
            $store->persist($userId, $template, builtin: false);
        } catch (\Omnichannel\Addons\AiPrompt\Exceptions\AiProviderTemplateException $exception) {
            Notification::make()
                ->title(__('seo-content-ai::filament.ai_connection.custom_validation_failed'))
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        } catch (\Throwable $exception) {
            Notification::make()
                ->title(__('seo-content-ai::filament.ai_connection.custom_validation_failed'))
                ->body(\Omnichannel\Addons\AiPrompt\Services\ProviderTemplates\AiProviderSecureHttpClient::redact($exception->getMessage()))
                ->danger()
                ->send();

            return;
        }

        $this->callHook('beforeCreate');
        $createData = [
            'provider' => $template->providerKey,
            'name' => trim((string) ($custom['provider_name'] ?? $template->providerName)),
            'api_key' => $data['api_key'] ?? '',
            'status' => $data['status'] ?? 'active',
            'user_id' => $userId,
            'is_global' => false,
            'metadata' => [],
            'paid_locked' => $data['paid_locked'] ?? false,
        ];
        $createData = $this->mutateFormDataBeforeCreate($createData);
        $this->record = $this->handleRecordCreation($createData);
        if ($this->record instanceof \App\Models\ApiConnection) {
            $store->applyToConnection($userId, $this->record, $template);
            $this->seedManualModels($this->record, (string) ($custom['manual_models'] ?? ''));
        }
        $this->form->model($this->getRecord())->saveRelationships();
        $this->callHook('afterCreate');
        $this->afterCreate();

        Notification::make()
            ->success()
            ->title(__('filament-panels::resources/pages/create-record.notifications.created.title'))
            ->send();

        if ($another) {
            $this->form->fill();
            $this->redirect(static::getResource()::getUrl('create'));

            return;
        }

        $this->redirect($this->getRedirectUrl());
    }

    private function seedManualModels(\App\Models\ApiConnection $connection, string $raw): void
    {
        $lines = preg_split('/[\r\n,]+/', $raw) ?: [];
        $models = [];
        foreach ($lines as $line) {
            $id = trim((string) $line);
            if ($id !== '') {
                $models[] = $id;
            }
        }
        if ($models === []) {
            return;
        }

        foreach (array_values(array_unique($models)) as $index => $modelId) {
            \Omnichannel\Addons\AiPrompt\Models\SeoAiModel::query()->updateOrCreate(
                [
                    'api_connection_id' => (int) $connection->id,
                    'raw_model_name' => $modelId,
                ],
                [
                    'display_name' => $modelId,
                    'category' => \Omnichannel\Addons\Seo\Support\AiModelCategory::GEMINI_FLASH,
                    'priority' => 100 - $index,
                    'status' => \Omnichannel\Addons\AiPrompt\Models\SeoAiModel::STATUS_ACTIVE,
                    'capabilities' => [
                        'source' => (string) $connection->provider,
                        'language_suitability' => 'unknown',
                        'manual' => true,
                    ],
                ],
            );
        }
    }
}
