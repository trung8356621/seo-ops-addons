<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Filament\Resources\AiConnectionResource\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page as ResourcePage;
use Illuminate\Support\HtmlString;
use Omnichannel\Addons\AiPrompt\Exceptions\GoogleDriveApiException;
use Omnichannel\Addons\AiPrompt\Filament\Resources\AiConnectionResource;
use Omnichannel\Addons\AiPrompt\Models\GoogleDriveConnection;
use Omnichannel\Addons\AiPrompt\Models\GoogleDriveFile;
use Omnichannel\Addons\AiPrompt\Services\GoogleDrive\GoogleDriveConnectionService;
use Omnichannel\Addons\AiPrompt\Services\GoogleDrive\GoogleDriveOAuthService;
use Omnichannel\Addons\AiPrompt\Services\GoogleDrive\GoogleDriveSyncService;
use Omnichannel\Addons\Seo\Filament\Concerns\HidesFilamentPageHeader;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use Omnichannel\Addons\Seo\Support\SeoConnectionContext;

class EditGoogleDriveApiConnection extends ResourcePage implements HasForms
{
    use HidesFilamentPageHeader;
    use InteractsWithForms;

    protected static string $resource = AiConnectionResource::class;

    protected static ?string $slug = 'google-drive/{record}/edit';

    protected static string $view = 'seo-content-ai::filament.pages.seo-settings-api-form';

    protected static bool $shouldRegisterNavigation = false;

    public int $driveConnectionId = 0;

    /** @var array<string, mixed> */
    public ?array $data = [];

    /** @var array<string, mixed> read-only display state (not form state) */
    public array $display = [];

    /** @var array<string, string> folder id => name */
    public array $folderOptions = [];

    private GoogleDriveConnectionService $drive;

    private GoogleDriveOAuthService $oauth;

    public function boot(GoogleDriveConnectionService $drive, GoogleDriveOAuthService $oauth): void
    {
        $this->drive = $drive;
        $this->oauth = $oauth;
    }

    public static function canAccess(array $parameters = []): bool
    {
        return SeoAccessControl::canAccessManagerFeatures();
    }

    public function mount(int|string $record): void
    {
        $this->driveConnectionId = (int) $record;
        $connection = $this->connection();
        if ($connection === null) {
            abort(404);
        }

        $this->loadFolderOptions($connection, silent: true);
        $this->fillForm($connection);
        $this->notifyOAuthFlash();
    }

    public function getTitle(): string
    {
        return __('seo-content-ai::google_drive.edit_title');
    }

    public function form(Form $form): Form
    {
        $t = static fn (string $key): string => __('seo-content-ai::google_drive.'.$key);

        return $form
            ->statePath('data')
            ->schema([
                Section::make($t('section_status'))
                    ->columns(2)
                    ->schema([
                        Placeholder::make('status_label')->label($t('status'))
                            ->content(fn (): string => (string) ($this->display['status_label'] ?? '—')),
                        Placeholder::make('account_email')->label($t('account_email'))
                            ->content(fn (): string => (string) (($this->display['account_email'] ?? '') ?: '—')),
                        Placeholder::make('token_expires_at')->label($t('token_expires_at'))
                            ->content(fn (): string => (string) ($this->display['token_expires_at'] ?? '—')),
                        Placeholder::make('last_checked_at')->label($t('last_checked_at'))
                            ->content(fn (): string => (string) ($this->display['last_checked_at'] ?? '—')),
                        Placeholder::make('last_error')->label($t('last_error'))
                            ->content(fn (): string => (string) (($this->display['last_error'] ?? '') ?: '—'))
                            ->columnSpanFull(),
                    ]),
                Section::make($t('section_oauth_app'))
                    ->description($t('section_oauth_app_help'))
                    ->schema([
                        TextInput::make('name')->label($t('name'))->required()->maxLength(120),
                        TextInput::make('oauth_client_id')->label($t('client_id'))->maxLength(255),
                        TextInput::make('oauth_client_secret')->label($t('client_secret'))
                            ->password()->revealable()->maxLength(255)
                            ->helperText(fn (): string => ($this->display['has_client_secret'] ?? false)
                                ? $t('client_secret_saved')
                                : $t('client_secret_missing')),
                        TextInput::make('callback_url')->label($t('callback_url'))
                            ->disabled()->dehydrated(false)
                            ->helperText($t('callback_url_help')),
                        Placeholder::make('scopes')->label($t('scopes'))
                            ->content(new HtmlString('<code>'.e(implode(' ', GoogleDriveOAuthService::SCOPES)).'</code>'))
                            ->helperText($t('scopes_help')),
                    ]),
                Section::make($t('section_root_folder'))
                    ->description($t('section_root_folder_help'))
                    ->schema([
                        Placeholder::make('root_folder_current')->label($t('root_folder_current'))
                            ->content(fn (): string => (string) ($this->display['root_folder_current'] ?? '—')),
                        Select::make('root_folder_id')->label($t('root_folder_select'))
                            ->options(fn (): array => $this->folderOptions)
                            ->searchable()
                            ->placeholder($t('root_folder_placeholder'))
                            ->disabled(fn (): bool => ! ($this->display['is_connected'] ?? false)),
                    ]),
                Section::make($t('section_sync'))
                    ->columns(3)
                    ->schema([
                        Placeholder::make('last_synced_at')->label($t('last_synced_at'))
                            ->content(fn (): string => (string) ($this->display['last_synced_at'] ?? '—')),
                        Placeholder::make('indexed_items')->label($t('indexed_items'))
                            ->content(fn (): string => (string) ($this->display['indexed_items'] ?? '0')),
                        Placeholder::make('change_cursor')->label($t('change_cursor'))
                            ->content(fn (): string => ($this->display['has_change_cursor'] ?? false) ? $t('yes') : $t('no')),
                    ]),
            ]);
    }

    protected function getHeaderActions(): array
    {
        $connection = $this->connection();
        if ($connection === null) {
            return [];
        }

        $status = $this->drive->resolveEffectiveStatus($connection);
        $connected = in_array($status, ['connected', 'token_expired'], true);
        $t = static fn (string $key): string => __('seo-content-ai::google_drive.'.$key);

        // Not disabled from a snapshot: header actions are cached in booted(), before
        // save() runs, and credentials typed but not saved live only in form state.
        // startAuthorization() persists typed credentials, then checks the stored ones.
        $actions = [
            Action::make($connected ? 'reconnect' : 'connect')
                ->label($connected ? $t('reconnect') : $t('connect'))
                ->icon($connected ? 'heroicon-o-arrow-path' : 'heroicon-o-link')
                ->tooltip($this->drive->hasOAuthApp($connection) ? null : $t('oauth_app_required'))
                ->action('startAuthorization'),
        ];

        if ($connected || $status === 'reauthorization_required') {
            $actions[] = Action::make('test')->label($t('test_connection'))->icon('heroicon-o-signal')
                ->action('testConnection');
        }

        if ($connected) {
            $actions[] = Action::make('refreshFolders')->label($t('refresh_folders'))->icon('heroicon-o-folder')
                ->color('gray')->action('refreshFolders');
            $actions[] = Action::make('createRootFolder')->label($t('create_root_folder'))->icon('heroicon-o-folder-plus')
                ->color('gray')
                ->form([
                    TextInput::make('folder_name')->label($t('folder_name'))
                        ->default(GoogleDriveConnectionService::DEFAULT_ROOT_FOLDER_NAME)
                        ->required()->maxLength(120),
                ])
                ->action(fn (array $data) => $this->createRootFolder((string) ($data['folder_name'] ?? '')));
            $actions[] = Action::make('syncNow')->label($t('sync_now'))->icon('heroicon-o-arrows-right-left')
                ->color('gray')
                ->disabled(trim((string) $connection->root_folder_id) === '')
                ->action('syncNow');
        }

        if ($this->drive->hasTokens($connection) || $status === 'reauthorization_required') {
            $actions[] = Action::make('disconnect')->label($t('disconnect'))->icon('heroicon-o-x-circle')
                ->color('danger')->requiresConfirmation()
                ->modalDescription($t('disconnect_confirm'))
                ->action('disconnectConnection');
        }

        return $actions;
    }

    public function save(): void
    {
        $connection = $this->mutableConnection();
        if ($connection === null) {
            return;
        }

        $data = $this->form->getState();
        $this->drive->saveSettings($connection, [
            'name' => (string) ($data['name'] ?? ''),
            'oauth_client_id' => (string) ($data['oauth_client_id'] ?? ''),
            'oauth_client_secret' => (string) ($data['oauth_client_secret'] ?? ''),
        ]);

        $folderId = trim((string) ($data['root_folder_id'] ?? ''));
        if ($folderId !== '' && $folderId !== (string) $connection->root_folder_id && $this->drive->isConnected($connection)) {
            try {
                $this->drive->selectRootFolder($connection, $folderId);
            } catch (GoogleDriveApiException $e) {
                $this->fail($e);

                return;
            }
        }

        Notification::make()->title(__('seo-content-ai::google_drive.saved'))->success()->send();
        $this->fillForm($connection->fresh() ?? $connection);
    }

    /**
     * Start OAuth from the stored (encrypted) client secret. Credentials typed in the
     * form but not saved yet are persisted first; a blank secret keeps the stored one.
     */
    public function startAuthorization(): void
    {
        $connection = $this->mutableConnection();
        if ($connection === null) {
            return;
        }

        $state = $this->form->getRawState();
        $clientId = trim((string) ($state['oauth_client_id'] ?? ''));
        $secret = trim((string) ($state['oauth_client_secret'] ?? ''));
        if (($clientId !== '' && $clientId !== (string) $connection->oauth_client_id) || $secret !== '') {
            $connection = $this->drive->saveSettings($connection, [
                'oauth_client_id' => $clientId,
                'oauth_client_secret' => $secret,
            ]);
            $this->fillForm($connection->fresh() ?? $connection);
        }

        $hash = SeoConnectionContext::hash();
        if ($hash === null || ! $this->oauth->hasOAuthApp($connection)) {
            Notification::make()->title(__('seo-content-ai::google_drive.oauth_app_required'))->danger()->send();

            return;
        }

        $status = $this->drive->resolveEffectiveStatus($connection);
        $this->redirect(route(GoogleDriveOAuthService::REDIRECT_ROUTE, [
            'connection_hash' => $hash,
            'record' => $connection->id,
            'reconnect' => in_array($status, ['connected', 'token_expired', 'reauthorization_required'], true) ? 1 : 0,
        ]));
    }

    public function testConnection(): void
    {
        $connection = $this->mutableConnection();
        if ($connection === null) {
            return;
        }

        $result = $this->drive->testConnection($connection);
        $this->fillForm($connection->fresh() ?? $connection);

        Notification::make()
            ->title($result['ok'] ? __('seo-content-ai::google_drive.test_success') : __('seo-content-ai::google_drive.test_failed'))
            ->body($result['ok'] ? (string) $result['account_email'] : $result['message'])
            ->{$result['ok'] ? 'success' : 'danger'}()
            ->send();
    }

    public function refreshFolders(): void
    {
        $connection = $this->mutableConnection();
        if ($connection === null) {
            return;
        }

        if ($this->loadFolderOptions($connection, silent: false)) {
            Notification::make()->title(__('seo-content-ai::google_drive.folders_refreshed'))
                ->body((string) count($this->folderOptions))->success()->send();
        }
        $this->fillForm($connection->fresh() ?? $connection);
    }

    public function createRootFolder(string $name): void
    {
        $connection = $this->mutableConnection();
        if ($connection === null) {
            return;
        }

        try {
            $connection = $this->drive->createRootFolder($connection, $name);
        } catch (GoogleDriveApiException $e) {
            $this->fail($e);

            return;
        }

        $this->folderOptions[(string) $connection->root_folder_id] = (string) $connection->root_folder_name;
        Notification::make()->title(__('seo-content-ai::google_drive.root_folder_created'))
            ->body((string) $connection->root_folder_name)->success()->send();
        $this->fillForm($connection);
    }

    public function syncNow(): void
    {
        $connection = $this->mutableConnection();
        if ($connection === null) {
            return;
        }

        try {
            $result = app(GoogleDriveSyncService::class)->sync($connection);
        } catch (GoogleDriveApiException $e) {
            $this->fail($e);
            $this->fillForm($connection->fresh() ?? $connection);

            return;
        }

        Notification::make()
            ->title(__('seo-content-ai::google_drive.sync_done'))
            ->body(__('seo-content-ai::google_drive.sync_summary', [
                'mode' => $result['mode'],
                'changed' => count($result['changed']),
                'removed' => count($result['removed']),
            ]))
            ->success()->send();
        $this->fillForm($connection->fresh() ?? $connection);
    }

    public function disconnectConnection(): void
    {
        $connection = $this->mutableConnection();
        if ($connection === null) {
            return;
        }

        $this->drive->disconnect($connection);
        $this->folderOptions = [];
        Notification::make()->title(__('seo-content-ai::google_drive.disconnected'))->success()->send();
        $this->fillForm($connection->fresh() ?? $connection);
    }

    private function connection(): ?GoogleDriveConnection
    {
        $userId = (int) auth()->id();

        return $this->drive->resolveByIdForOwner($this->drive->ownerIdForUser($userId), $this->driveConnectionId);
    }

    private function mutableConnection(): ?GoogleDriveConnection
    {
        if (! SeoAccessControl::canAccessManagerFeatures() || ! SeoAccessControl::canMutateInSeoPanel()) {
            Notification::make()->title(__('seo-content-ai::filament.keyword.workspace_save_denied'))->danger()->send();

            return null;
        }

        $connection = $this->connection();
        if ($connection === null) {
            abort(404);
        }

        return $connection;
    }

    private function loadFolderOptions(GoogleDriveConnection $connection, bool $silent): bool
    {
        $options = [];
        if (trim((string) $connection->root_folder_id) !== '') {
            $options[(string) $connection->root_folder_id] = (string) ($connection->root_folder_name ?: $connection->root_folder_id);
        }

        if ($this->drive->isConnected($connection)) {
            try {
                foreach ($this->drive->listSelectableRootFolders($connection) as $folder) {
                    $options[$folder['id']] = $folder['name'].' ('.substr($folder['id'], 0, 8).'…)';
                }
            } catch (GoogleDriveApiException $e) {
                $this->folderOptions = $options;
                if (! $silent) {
                    $this->fail($e);
                }

                return false;
            }
        }

        $this->folderOptions = $options;

        return true;
    }

    private function fillForm(GoogleDriveConnection $connection): void
    {
        $info = $this->drive->describe($connection);
        $root = $info['root_folder_id']
            ? ($info['root_folder_name'] ?: $info['root_folder_id']).' — '.$info['root_folder_id']
            : __('seo-content-ai::google_drive.root_folder_none');

        $this->display = [
            'has_client_secret' => $info['has_client_secret'],
            'status_label' => AiConnectionResource::formatStatusLabel($info['ui_status']),
            'is_connected' => in_array($info['status'], ['connected', 'token_expired'], true),
            'account_email' => (string) $info['account_email'],
            'token_expires_at' => $this->formatTime($info['token_expires_at']),
            'last_checked_at' => $this->formatTime($info['last_checked_at']),
            'last_synced_at' => $this->formatTime($info['last_synced_at']),
            'last_error' => (string) $info['last_error'],
            'root_folder_current' => $root,
            'has_change_cursor' => $info['has_change_cursor'],
            'indexed_items' => (string) GoogleDriveFile::query()
                ->where('connection_id', $connection->id)->where('removed', false)->count(),
        ];

        $this->form->fill([
            'name' => $info['name'],
            'oauth_client_id' => $info['oauth_client_id'],
            'oauth_client_secret' => '',
            'callback_url' => $this->oauth->redirectUri(),
            'root_folder_id' => $info['root_folder_id'],
        ]);

        // Filament caches header actions in booted(), before an action method runs.
        // Rebuild them so the buttons reflect the state just saved (empty = still mounting).
        if ($this->cachedHeaderActions !== []) {
            $this->cachedHeaderActions = [];
            $this->cacheHeaderActions();
        }
    }

    private function formatTime(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            return '—';
        }

        try {
            return \Carbon\Carbon::parse($value)->timezone(config('app.timezone'))->toDateTimeString();
        } catch (\Throwable) {
            return $value;
        }
    }

    private function fail(GoogleDriveApiException $e): void
    {
        Notification::make()
            ->title(\Illuminate\Support\Facades\Lang::has('seo-content-ai::google_drive.error_'.$e->kind)
                ? __('seo-content-ai::google_drive.error_'.$e->kind)
                : __('seo-content-ai::google_drive.request_failed'))
            ->body($e->getMessage())
            ->danger()
            ->send();
    }

    private function notifyOAuthFlash(): void
    {
        $success = session()->pull(GoogleDriveOAuthService::FLASH_SUCCESS);
        if (is_string($success) && $success !== '') {
            Notification::make()->title($success)->success()->send();
        }

        $error = session()->pull(GoogleDriveOAuthService::FLASH_ERROR);
        if (is_string($error) && $error !== '') {
            Notification::make()->title($error)->danger()->send();
        }
    }
}
