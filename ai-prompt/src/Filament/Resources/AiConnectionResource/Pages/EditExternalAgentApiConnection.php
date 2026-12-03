<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Filament\Resources\AiConnectionResource\Pages;

use App\Api\ExternalAgent\ExternalAgentConnectionManager;
use App\Api\ExternalAgent\ExternalAgentGuidePackage;
use App\Api\ExternalAgent\ExternalAgentScopeCatalog;
use App\Models\ExternalAgentConnection;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Components\Actions\Action as FormInputAction;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page as ResourcePage;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Omnichannel\Addons\AiPrompt\Filament\Resources\AiConnectionResource;
use Omnichannel\Addons\Seo\Filament\Concerns\HidesFilamentPageHeader;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EditExternalAgentApiConnection extends ResourcePage implements HasForms
{
    use HidesFilamentPageHeader;
    use InteractsWithForms;

    protected static string $resource = AiConnectionResource::class;

    protected static ?string $slug = 'external-agent/{record}/edit';

    protected static string $view = 'seo-content-ai::filament.pages.seo-settings-api-form';

    protected static bool $shouldRegisterNavigation = false;

    public int $recordId = 0;

    public ?string $revealedApiKey = null;

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function canAccess(array $parameters = []): bool
    {
        return AiConnectionResource::canViewAny();
    }

    public function mount(int|string $record): void
    {
        $connection = $this->resolveConnection((int) $record);
        if (! $connection instanceof ExternalAgentConnection) {
            abort(404);
        }

        $this->recordId = (int) $connection->id;

        $flashedId = (int) session()->pull('external_agent_revealed_id', 0);
        $flashedKey = session()->pull('external_agent_revealed_key');
        if ($flashedId === $this->recordId && is_string($flashedKey) && $flashedKey !== '') {
            $this->revealedApiKey = $flashedKey;
        }

        $this->fillFormFromConnection($connection);
    }

    public function getTitle(): string
    {
        return __('seo-content-ai::filament.api_connections.edit_external_agent');
    }

    public function form(Form $form): Form
    {
        $manager = app(ExternalAgentConnectionManager::class);
        $connection = $this->resolveConnection($this->recordId);
        $mcpUrl = $manager->mcpServerUrl();
        $contextUrl = $manager->agentContextUrl();

        return $form
            ->schema([
                Forms\Components\Section::make(__('seo-content-ai::filament.api_connections.external_agent_revealed_title'))
                    ->description(__('seo-content-ai::filament.api_connections.external_agent_revealed_hint'))
                    ->visible(fn (): bool => is_string($this->revealedApiKey) && $this->revealedApiKey !== '')
                    ->schema([
                        Forms\Components\TextInput::make('revealed_api_key_display')
                            ->label(__('seo-content-ai::filament.api_connections.external_agent_api_key'))
                            ->default(fn (): string => (string) $this->revealedApiKey)
                            ->formatStateUsing(fn (): string => (string) $this->revealedApiKey)
                            ->readOnly()
                            ->dehydrated(false)
                            ->suffixAction(
                                FormInputAction::make('copy_revealed_api_key')
                                    ->label(__('seo-content-ai::filament.api_connections.copy'))
                                    ->icon('heroicon-o-clipboard-document')
                                    ->alpineClickHandler(function (): string {
                                        $key = Js::from((string) $this->revealedApiKey);
                                        $message = Js::from(__('seo-content-ai::filament.api_connections.copied'));

                                        return "(async () => { await navigator.clipboard.writeText({$key}); \$tooltip({$message}, { timeout: 1500 }); })()";
                                    })
                            ),
                    ]),
                Forms\Components\Section::make(__('seo-content-ai::filament.api_connections.external_agent_connection_info'))
                    ->schema([
                        Forms\Components\TextInput::make('mcp_server_url')
                            ->label(__('seo-content-ai::filament.api_connections.external_agent_mcp_url'))
                            ->readOnly()
                            ->dehydrated(false)
                            ->suffixAction(
                                FormInputAction::make('copy_mcp_url')
                                    ->label(__('seo-content-ai::filament.api_connections.copy'))
                                    ->icon('heroicon-o-clipboard-document')
                                    ->alpineClickHandler(function () use ($mcpUrl): string {
                                        $url = Js::from($mcpUrl);
                                        $message = Js::from(__('seo-content-ai::filament.api_connections.copied'));

                                        return "(async () => { await navigator.clipboard.writeText({$url}); \$tooltip({$message}, { timeout: 1500 }); })()";
                                    })
                            ),
                        Forms\Components\TextInput::make('agent_context_url')
                            ->label(__('seo-content-ai::filament.api_connections.external_agent_context_url'))
                            ->helperText(__('seo-content-ai::filament.api_connections.external_agent_context_url_hint'))
                            ->readOnly()
                            ->dehydrated(false)
                            ->suffixAction(
                                FormInputAction::make('copy_agent_context_url')
                                    ->label(__('seo-content-ai::filament.api_connections.copy'))
                                    ->icon('heroicon-o-clipboard-document')
                                    ->alpineClickHandler(function () use ($contextUrl): string {
                                        $url = Js::from($contextUrl);
                                        $message = Js::from(__('seo-content-ai::filament.api_connections.copied'));

                                        return "(async () => { await navigator.clipboard.writeText({$url}); \$tooltip({$message}, { timeout: 1500 }); })()";
                                    })
                            ),
                        Forms\Components\Placeholder::make('key_status_summary')
                            ->label(__('seo-content-ai::filament.api_connections.external_agent_key_status'))
                            ->content(function () use ($connection): HtmlString {
                                if (! $connection instanceof ExternalAgentConnection) {
                                    return new HtmlString('—');
                                }
                                $prefix = $connection->key_prefix ? e($connection->key_prefix).'…' : '—';
                                $keyState = $connection->isKeyRevoked()
                                    ? __('seo-content-ai::filament.api_connections.external_agent_key_revoked')
                                    : __('seo-content-ai::filament.api_connections.external_agent_key_active');
                                $lastConnected = $connection->last_connected_at !== null
                                    ? $connection->last_connected_at->toDateTimeString()
                                    : __('seo-content-ai::filament.api_connections.never_connected');

                                return new HtmlString(
                                    '<div class="text-sm space-y-1">'
                                    .'<div><strong>Prefix:</strong> <code>'.$prefix.'</code> ('.e($keyState).')</div>'
                                    .'<div><strong>'.e(__('seo-content-ai::filament.api_connections.last_connected_at')).':</strong> '.e($lastConnected).'</div>'
                                    .'</div>'
                                );
                            }),
                    ])
                    ->columns(2),
                Forms\Components\Section::make(__('seo-content-ai::filament.api_connections.external_agent_heading'))
                    ->schema([
                        Forms\Components\TextInput::make('name')
                            ->label(__('seo-content-ai::filament.ai_connection.name'))
                            ->required()
                            ->maxLength(120),
                        Forms\Components\Select::make('status')
                            ->label(__('seo-content-ai::filament.ai_connection.status'))
                            ->options([
                                'active' => __('seo-content-ai::filament.api_connections.status_active'),
                                'inactive' => __('seo-content-ai::filament.api_connections.status_inactive'),
                            ])
                            ->required()
                            ->native(false),
                        Forms\Components\Select::make('site_id')
                            ->label(__('seo-content-ai::filament.api_connections.external_agent_site_scope'))
                            ->placeholder(__('seo-content-ai::filament.api_connections.external_agent_all_sites'))
                            ->options(fn (): array => $this->siteOptions())
                            ->searchable()
                            ->native(false),
                        Forms\Components\CheckboxList::make('scopes')
                            ->label(__('seo-content-ai::filament.api_connections.external_agent_scopes'))
                            ->options(ExternalAgentScopeCatalog::labels())
                            ->required()
                            ->helperText(__('seo-content-ai::filament.api_connections.external_agent_scopes_help'))
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
            ])
            ->statePath('data');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('download_agent_guide')
                ->label(__('seo-content-ai::filament.api_connections.external_agent_download_guide'))
                ->tooltip(__('seo-content-ai::filament.api_connections.external_agent_download_guide_help'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn (): StreamedResponse => $this->downloadAgentGuide()),
            Action::make('test_connection')
                ->label(__('seo-content-ai::filament.api_connections.test_connection'))
                ->icon('heroicon-o-signal')
                ->form(fn (): array => [
                    Forms\Components\TextInput::make('test_api_key')
                        ->label(__('seo-content-ai::filament.api_connections.external_agent_test_key_input'))
                        ->helperText(__('seo-content-ai::filament.api_connections.external_agent_test_key_help'))
                        ->default((string) ($this->revealedApiKey ?? ''))
                        ->password()
                        ->revealable(),
                ])
                ->action(function (array $data): void {
                    $this->runConnectionTest((string) ($data['test_api_key'] ?? ''));
                }),
            Action::make('rotate_key')
                ->label(__('seo-content-ai::filament.api_connections.external_agent_rotate_key'))
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->requiresConfirmation()
                ->action(function (): void {
                    if (! SeoAccessControl::canMutateInSeoPanel()) {
                        $this->denyMutation();

                        return;
                    }
                    $connection = $this->resolveConnection($this->recordId);
                    if (! $connection instanceof ExternalAgentConnection) {
                        return;
                    }
                    $rotated = app(ExternalAgentConnectionManager::class)->rotateKey($connection);
                    $this->revealedApiKey = $rotated['raw_key'];
                    $this->fillFormFromConnection($rotated['connection']);

                    Notification::make()
                        ->title(__('seo-content-ai::filament.api_connections.external_agent_key_rotated'))
                        ->success()
                        ->send();
                }),
            Action::make('revoke_key')
                ->label(__('seo-content-ai::filament.api_connections.external_agent_revoke_key'))
                ->icon('heroicon-o-no-symbol')
                ->color('danger')
                ->requiresConfirmation()
                ->action(function (): void {
                    if (! SeoAccessControl::canMutateInSeoPanel()) {
                        $this->denyMutation();

                        return;
                    }
                    $connection = $this->resolveConnection($this->recordId);
                    if (! $connection instanceof ExternalAgentConnection) {
                        return;
                    }
                    $revoked = app(ExternalAgentConnectionManager::class)->revokeKey($connection);
                    $this->revealedApiKey = null;
                    $this->fillFormFromConnection($revoked);

                    Notification::make()
                        ->title(__('seo-content-ai::filament.api_connections.external_agent_key_revoked_toast'))
                        ->success()
                        ->send();
                }),
        ];
    }

    public function save(): void
    {
        if (! SeoAccessControl::canMutateInSeoPanel()) {
            $this->denyMutation();

            return;
        }

        $connection = $this->resolveConnection($this->recordId);
        if (! $connection instanceof ExternalAgentConnection) {
            abort(404);
        }

        $data = $this->form->getState();
        $siteId = isset($data['site_id']) && is_numeric($data['site_id']) ? (int) $data['site_id'] : null;

        try {
            $updated = app(ExternalAgentConnectionManager::class)->updateSettings(
                connection: $connection,
                name: (string) ($data['name'] ?? ''),
                scopes: $data['scopes'] ?? [],
                siteId: $siteId,
                active: (string) ($data['status'] ?? 'inactive') === 'active',
            );
        } catch (\InvalidArgumentException $e) {
            Notification::make()
                ->title($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->fillFormFromConnection($updated);

        Notification::make()
            ->title(__('seo-content-ai::filament.api_connections.external_agent_saved'))
            ->success()
            ->send();
    }

    /**
     * Agent guide ZIP (AGENTS.md router + README + module Skill/Prompts) shared by every MCP-compatible
     * agent. Contains the MCP Server URL only — never the API Key, raw prompts or customer data.
     */
    public function downloadAgentGuide(): StreamedResponse
    {
        $content = app(ExternalAgentGuidePackage::class)->buildZip();

        return response()->streamDownload(
            static function () use ($content): void {
                echo $content;
            },
            ExternalAgentGuidePackage::FILENAME,
            [
                'Content-Type' => ExternalAgentGuidePackage::CONTENT_TYPE,
                'Content-Length' => (string) strlen($content),
            ],
        );
    }

    private function runConnectionTest(string $rawKey): void
    {
        $connection = $this->resolveConnection($this->recordId);
        if (! $connection instanceof ExternalAgentConnection) {
            return;
        }

        $rawKey = trim($rawKey);
        if ($rawKey === '' && is_string($this->revealedApiKey) && $this->revealedApiKey !== '') {
            $rawKey = $this->revealedApiKey;
        }

        if ($rawKey === '') {
            if (! $connection->isUsable()) {
                Notification::make()
                    ->title(__('seo-content-ai::filament.api_connections.test_failed'))
                    ->body(__('seo-content-ai::filament.api_connections.external_agent_test_inactive_or_revoked'))
                    ->danger()
                    ->send();

                return;
            }

            Notification::make()
                ->title(__('seo-content-ai::filament.api_connections.external_agent_test_key_required'))
                ->warning()
                ->send();

            return;
        }

        $payload = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'connection.ping',
                'arguments' => [],
            ],
        ]);

        $subRequest = HttpRequest::create(
            '/api/v1/external-agent/mcp',
            'POST',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$rawKey,
            ],
            $payload ?: '{}',
        );

        $response = app(\Illuminate\Contracts\Http\Kernel::class)->handle($subRequest);
        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getContent(), true);

        if ($status === 200 && is_array($decoded) && (($decoded['result']['structuredContent']['ok'] ?? false) === true)) {
            $resolvedId = (int) ($decoded['result']['structuredContent']['connection']['id'] ?? 0);
            if ($resolvedId === (int) $connection->id) {
                $this->fillFormFromConnection($connection->fresh() ?? $connection);

                Notification::make()
                    ->title(__('seo-content-ai::filament.api_connections.test_success'))
                    ->body(__('seo-content-ai::filament.api_connections.external_agent_test_ok', [
                        'scopes' => implode(', ', $connection->scopeList()),
                    ]))
                    ->success()
                    ->send();

                return;
            }
        }

        $errorMessage = (string) ($decoded['error']['message'] ?? "HTTP {$status}");
        Notification::make()
            ->title(__('seo-content-ai::filament.api_connections.test_failed'))
            ->body($errorMessage)
            ->danger()
            ->send();
    }

    private function resolveConnection(int $id): ?ExternalAgentConnection
    {
        if ($id <= 0) {
            return null;
        }

        return ExternalAgentConnection::query()->find($id);
    }

    private function fillFormFromConnection(ExternalAgentConnection $connection): void
    {
        $this->form->fill([
            'mcp_server_url' => app(ExternalAgentConnectionManager::class)->mcpServerUrl(),
            'agent_context_url' => app(ExternalAgentConnectionManager::class)->agentContextUrl(),
            'revealed_api_key_display' => (string) ($this->revealedApiKey ?? ''),
            'name' => (string) $connection->name,
            'status' => (string) $connection->status,
            'site_id' => $connection->site_id,
            'scopes' => $connection->scopeList(),
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function siteOptions(): array
    {
        try {
            $user = auth()->user();
            if (! $user instanceof \App\Models\User) {
                return [];
            }

            return app(\App\Core\Sites\SiteAccess::class)
                ->accessibleSitesQuery($user)
                ->orderBy('domain')
                ->pluck('domain', 'id')
                ->map(static fn (mixed $domain, mixed $id): string => (string) $domain.' (#'.(int) $id.')')
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    private function denyMutation(): void
    {
        Notification::make()
            ->title(__('seo-content-ai::filament.keyword.workspace_save_denied'))
            ->danger()
            ->send();
    }
}
