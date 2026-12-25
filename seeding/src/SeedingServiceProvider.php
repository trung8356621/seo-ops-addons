<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seeding;

use App\Core\Capability\CapabilityRegistry;
use App\Core\Event\ArticleIndexStatusChanged;
use App\Core\Event\EventBus;
use App\Core\Settings\SettingsSectionRegistry;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Omnichannel\Addons\Seeding\Console\SeedingDbCheckCommand;
use Omnichannel\Addons\Seeding\Filament\Pages\SeedingTopicsPage;
use Omnichannel\Addons\Seeding\Http\Controllers\SeedingBootstrapController;
use Omnichannel\Addons\Seeding\Http\Controllers\SeedingCommentGenerateController;
use Omnichannel\Addons\Seeding\Http\Controllers\SeedingCommentPromptController;
use Omnichannel\Addons\Seeding\Http\Controllers\SeedingFeedController;
use Omnichannel\Addons\Seeding\Http\Controllers\SeedingHealthController;
use Omnichannel\Addons\Seeding\Http\Controllers\SeedingLinkAssignmentController;
use Omnichannel\Addons\Seeding\Http\Controllers\SeedingLinkPreviewController;
use Omnichannel\Addons\Seeding\Http\Controllers\SeedingLinkPreviewImageController;
use Omnichannel\Addons\Seeding\Http\Controllers\SeedingManagerReportsController;
use Omnichannel\Addons\Seeding\Http\Controllers\SeedingManagerSocialAccountsController;
use Omnichannel\Addons\Seeding\Http\Controllers\SeedingManagerTopicsController;
use Omnichannel\Addons\Seeding\Http\Controllers\SeedingReportController;
use Omnichannel\Addons\Seeding\Http\Controllers\SeedingShareTopicController;
use Omnichannel\Addons\Seeding\Http\Controllers\SeedingTopicController;
use Omnichannel\Addons\Seeding\Http\Controllers\WebsiteShareFeedController;
use Omnichannel\Addons\Seeding\LinkIntelligence\LinkExtractor;
use Omnichannel\Addons\Seeding\LinkIntelligence\UrlNormalizer;
use Omnichannel\Addons\Seeding\Listeners\ArticleIndexStatusChangedListener;
use Omnichannel\Addons\Seeding\Services\SeedingCommentGenerateHistoryService;
use Omnichannel\Addons\Seeding\Services\SeedingCommentGenerateService;
use Omnichannel\Addons\Seeding\Services\SeedingCommentPromptService;
use Omnichannel\Addons\Seeding\Services\SeedingDatabaseConnectionService;
use Omnichannel\Addons\Seeding\Services\SeedingLinkAssignmentService;
use Omnichannel\Addons\Seeding\Services\SeedingLinkPreviewService;
use Omnichannel\Addons\Seeding\Services\SeedingReportService;
use Omnichannel\Addons\Seeding\Services\SeedingSharedTopicService;
use Omnichannel\Addons\Seeding\Services\SeedingSocialAccountService;
use Omnichannel\Addons\Seeding\Services\SeedingSocialPlatformDetector;
use Omnichannel\Addons\Seeding\Services\WebsiteShareJobService;
use Omnichannel\Addons\Seeding\Services\WebsiteShareContentService;
use Omnichannel\Addons\Seeding\Settings\SeedingSettingsSectionContributor;
use Omnichannel\Addons\Seeding\Support\SeedingAccess;
use Omnichannel\Addons\Seeding\Support\SeedingDatabaseHealth;
use Omnichannel\Addons\Seeding\Support\SeedingOutboundUrlPolicy;
use Omnichannel\Addons\Seeding\Support\SeedingServiceHealth;
use Omnichannel\Addons\Seeding\Support\SeedingServiceResolver;
use Omnichannel\Addons\Seeding\Support\SeedingTargetCalculator;
use Omnichannel\Addons\Seeding\Support\SeedingTopicAuthorization;
use Omnichannel\Addons\Seeding\Support\SeedingVite;
use Omnichannel\Addons\Seeding\System\WebsiteShareGenerateCapabilityHandler;
use Throwable;

final class SeedingServiceProvider extends ServiceProvider
{
    public const SLUG = 'seeding';

    public function register(): void
    {
        $this->app->singleton(UrlNormalizer::class);
        $this->app->singleton(LinkExtractor::class);
        $this->app->singleton(SeedingSocialPlatformDetector::class);
        $this->app->singleton(SeedingTargetCalculator::class);
        $this->app->singleton(SeedingSharedTopicService::class);
        $this->app->singleton(SeedingLinkAssignmentService::class);
        $this->app->singleton(SeedingSocialAccountService::class);
        $this->app->singleton(SeedingReportService::class);
        $this->app->singleton(WebsiteShareJobService::class);
        $this->app->singleton(WebsiteShareContentService::class);
        $this->app->singleton(WebsiteShareGenerateCapabilityHandler::class);
        $this->app->singleton(SeedingCommentPromptService::class);
        $this->app->singleton(SeedingCommentGenerateHistoryService::class);
        $this->app->singleton(SeedingCommentGenerateService::class);
        $this->app->singleton(\Omnichannel\Addons\Seeding\Services\SeedingSocialContextResolver::class);
        $this->app->singleton(SeedingOutboundUrlPolicy::class);
        $this->app->singleton(SeedingLinkPreviewService::class);
        $this->app->singleton(SeedingTopicAuthorization::class);
        $this->app->singleton(SeedingAccess::class);
        $this->app->singleton(SeedingServiceResolver::class);
        $this->app->singleton(SeedingDatabaseConnectionService::class);
        $this->app->singleton(SeedingDatabaseHealth::class);
        $this->app->singleton(SeedingServiceHealth::class);
        $this->app->singleton(SeedingSettingsSectionContributor::class);
        $this->app->singleton(SeedingVite::class);
        $this->app->singleton(\Omnichannel\Addons\Seeding\Support\SeedingRoleAssignment::class);
        $this->app->singleton(\Omnichannel\Addons\Seeding\Members\SeedingMembersSectionContributor::class);
        $this->app->singleton(\Omnichannel\Addons\Seeding\System\SeedingCommentGenerateCapabilityHandler::class);
        $this->app->singleton(\Omnichannel\Addons\Seeding\System\SeedingAgentSkillContributor::class);

        $this->registerCapabilities();
        $this->registerSystemCapability();
    }

    private function registerSystemCapability(): void
    {
        if (! class_exists(\App\System\Capability\SystemCapabilityRegistry::class)) {
            return;
        }

        /** @var \App\System\Capability\SystemCapabilityRegistry $registry */
        $registry = $this->app->make(\App\System\Capability\SystemCapabilityRegistry::class);
        foreach ([
            [
                'key' => \Omnichannel\Addons\Seeding\System\SeedingCommentGenerateCapabilityHandler::KEY,
                'handler' => \Omnichannel\Addons\Seeding\System\SeedingCommentGenerateCapabilityHandler::class,
            ],
            [
                'key' => WebsiteShareGenerateCapabilityHandler::KEY,
                'handler' => WebsiteShareGenerateCapabilityHandler::class,
            ],
        ] as $definition) {
            if ($registry->has($definition['key'])) {
                continue;
            }
            $registry->register(new \App\System\Capability\SystemCapabilityDefinition(
                key: $definition['key'],
                owner: self::SLUG,
                handler: $definition['handler'],
                sideEffectFree: false,
            ));
        }

        if ($this->app->bound(\App\System\Agent\Skills\SystemAgentSkillRegistry::class)) {
            $this->app->make(\App\System\Agent\Skills\SystemAgentSkillRegistry::class)
                ->registerContributor($this->app->make(\Omnichannel\Addons\Seeding\System\SeedingAgentSkillContributor::class));
        }
    }

    public function boot(): void
    {
        $root = dirname(__DIR__);
        // Active migration plane is owned via config/addon_migration_ownership.php → omi_seeding.
        // Do not loadMigrationsFrom() here — avoids accidental default-connection runs.
        $this->loadViewsFrom($root.'/resources/views', 'seeding');
        $this->loadTranslationsFrom($root.'/resources/lang', 'seeding');

        try {
            app(SeedingServiceResolver::class)->ensureCatalogRow();
        } catch (Throwable) {
            // DB outage / unmigrated — catalog row will be ensured once database is available.
        }

        try {
            app(SeedingDatabaseConnectionService::class)->bootstrap();
        } catch (Throwable) {
            // ENV / missing table — health endpoints report status; do not crash boot.
        }

        if ($this->app->bound(SettingsSectionRegistry::class)) {
            $settings = $this->app->make(SettingsSectionRegistry::class);
            if (! $settings->hasContributor(self::SLUG)) {
                $settings->register($this->app->make(SeedingSettingsSectionContributor::class));
            }
        }

        $this->registerMembersContributor();
        $this->registerAddonPermissions();
        $this->registerWorkspaceDestination();

        if ($this->app->runningInConsole()) {
            $this->commands([SeedingDbCheckCommand::class]);
        }

        $this->registerRoutes();
        $this->registerLegacyUiRedirects();
        $this->registerSeoPanelTopLevelNav();
        $this->registerIndexStatusListener();
    }

    private function registerMembersContributor(): void
    {
        if (! $this->app->bound(\App\Core\Members\MembersSectionRegistry::class)) {
            return;
        }

        $members = $this->app->make(\App\Core\Members\MembersSectionRegistry::class);
        $contributor = $this->app->make(\Omnichannel\Addons\Seeding\Members\SeedingMembersSectionContributor::class);
        if (! $members->has($contributor->addonSlug())) {
            $members->register($contributor);
        }
    }

    private function registerIndexStatusListener(): void
    {
        if (! $this->app->bound(EventBus::class)) {
            return;
        }

        /** @var EventBus $bus */
        $bus = $this->app->make(EventBus::class);
        $bus->listen(
            ArticleIndexStatusChanged::NAME,
            $this->app->make(ArticleIndexStatusChangedListener::class)
        );
    }

    private function registerAddonPermissions(): void
    {
        if (! $this->app->bound(\App\Core\Permissions\AddonPermissionRegistry::class)) {
            return;
        }

        /** @var \App\Core\Permissions\AddonPermissionRegistry $registry */
        $registry = $this->app->make(\App\Core\Permissions\AddonPermissionRegistry::class);
        $registry->register(self::SLUG, [
            SeedingAccess::ROLE_MANAGER,
            SeedingAccess::ROLE_TOPIC_CREATOR,
            SeedingAccess::ROLE_SEEDER,
        ]);

        try {
            $registry->ensureSynced();
        } catch (Throwable) {
            // Tables may not exist until migrate.
        }
    }

    private function registerWorkspaceDestination(): void
    {
        if (! $this->app->bound(\App\Core\Workspace\WorkspaceDestinationRegistry::class)) {
            return;
        }

        /** @var \App\Core\Workspace\WorkspaceDestinationRegistry $registry */
        $registry = $this->app->make(\App\Core\Workspace\WorkspaceDestinationRegistry::class);
        if ($registry->has('seeding')) {
            return;
        }

        $registry->register(new \App\Core\Workspace\WorkspaceDestination(
            key: 'seeding',
            label: 'Seeding',
            url: url('/seeding'),
            sort: 20,
            description: 'Feed seeding & quản lý chủ đề',
            icon: 'heroicon-o-chat-bubble-left-right',
            panelId: 'seeding',
            canAccess: static function (\App\Models\User $user): bool {
                if (! $user->canAccessPanel(\Filament\Facades\Filament::getPanel('seeding'))) {
                    return false;
                }

                return app(SeedingAccess::class)->canAccess($user);
            },
        ));
    }

    /**
     * Peer shortcut on SEO sidebar — top-level, not nested under SEO module.
     * Canonical surface remains /seeding (own Filament panel).
     */
    private function registerSeoPanelTopLevelNav(): void
    {
        Filament::serving(function (): void {
            $panelId = Filament::getCurrentPanel()?->getId();
            if (! in_array($panelId, ['seo', 'seo-main'], true)) {
                return;
            }

            if (! SeedingTopicsPage::canAccess()) {
                return;
            }

            $sort = 55;
            if (class_exists(\Omnichannel\Addons\Seo\Support\SeoUserNavigation::class)) {
                $sort = (int) constant(\Omnichannel\Addons\Seo\Support\SeoUserNavigation::class.'::SORT_SEEDING');
            }

            Filament::registerNavigationItems([
                NavigationItem::make(SeedingTopicsPage::getNavigationLabel())
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->url(url('/seeding'))
                    ->sort($sort)
                    ->isActiveWhen(static fn (): bool => request()->is('seeding') || request()->is('seeding/*')),
            ]);
        });
    }

    private function registerRoutes(): void
    {
        $middleware = [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            AuthenticateSession::class,
            ShareErrorsFromSession::class,
            VerifyCsrfToken::class,
            \Illuminate\Auth\Middleware\Authenticate::class,
            \App\Http\Middleware\EnsureActiveMemberAccess::class,
            SubstituteBindings::class,
        ];

        Route::middleware($middleware)
            ->prefix('api/seeding')
            ->group(function (): void {
                Route::get('/bootstrap', SeedingBootstrapController::class)
                    ->name('seeding.bootstrap');
                Route::get('/health', SeedingHealthController::class)
                    ->name('seeding.health');
                Route::get('/feed', SeedingFeedController::class)
                    ->name('seeding.feed');
                Route::post('/topics/share', SeedingShareTopicController::class)
                    ->name('seeding.topics.share');
                Route::get('/link-assignments', [SeedingLinkAssignmentController::class, 'index'])
                    ->name('seeding.link-assignments.index');
                Route::post('/link-assignments', [SeedingLinkAssignmentController::class, 'store'])
                    ->name('seeding.link-assignments.store');
                Route::put('/link-assignments/{assignmentId}', [SeedingLinkAssignmentController::class, 'update'])
                    ->whereNumber('assignmentId')
                    ->name('seeding.link-assignments.update');
                Route::delete('/link-assignments/{assignmentId}', [SeedingLinkAssignmentController::class, 'destroy'])
                    ->whereNumber('assignmentId')
                    ->name('seeding.link-assignments.destroy');
                Route::post('/link-assignments/import-local', [SeedingLinkAssignmentController::class, 'importLocal'])
                    ->name('seeding.link-assignments.import-local');
                Route::post('/reports', SeedingReportController::class)
                    ->name('seeding.reports.store');
                Route::post('/comments/generate', SeedingCommentGenerateController::class)
                    ->name('seeding.comments.generate');
                Route::post('/link-preview', SeedingLinkPreviewController::class)
                    ->name('seeding.link-preview');
                Route::get('/link-preview/image/{hash}', SeedingLinkPreviewImageController::class)
                    ->where('hash', '[a-f0-9]{40}')
                    ->name('seeding.link-preview.image');

                Route::get('/manager/comment-prompt', [SeedingCommentPromptController::class, 'show'])
                    ->name('seeding.manager.comment-prompt.show');
                Route::put('/manager/comment-prompt', [SeedingCommentPromptController::class, 'update'])
                    ->name('seeding.manager.comment-prompt.update');
                Route::get('/manager/comment-prompt/history', [SeedingCommentPromptController::class, 'history'])
                    ->name('seeding.manager.comment-prompt.history');
                Route::get('/manager/comment-prompt/history/{slot}', [SeedingCommentPromptController::class, 'historyShow'])
                    ->whereNumber('slot')
                    ->name('seeding.manager.comment-prompt.history.show');

                Route::get('/manager/topics', [SeedingManagerTopicsController::class, 'index'])
                    ->name('seeding.manager.topics');
                Route::post('/manager/topics/{topicId}/pause', [SeedingManagerTopicsController::class, 'pause'])
                    ->whereNumber('topicId')
                    ->name('seeding.manager.topics.pause');
                Route::post('/manager/topics/{topicId}/resume', [SeedingManagerTopicsController::class, 'resume'])
                    ->whereNumber('topicId')
                    ->name('seeding.manager.topics.resume');
                Route::post('/manager/topics/{topicId}/cancel', [SeedingManagerTopicsController::class, 'cancel'])
                    ->whereNumber('topicId')
                    ->name('seeding.manager.topics.cancel');

                Route::get('/manager/reports', [SeedingManagerReportsController::class, 'index'])
                    ->name('seeding.manager.reports');
                Route::get('/manager/reports/{reportId}/proof', [SeedingManagerReportsController::class, 'proof'])
                    ->whereNumber('reportId')
                    ->name('seeding.manager.reports.proof');
                Route::post('/manager/reports/{reportId}/approve', [SeedingManagerReportsController::class, 'approve'])
                    ->whereNumber('reportId')
                    ->name('seeding.manager.reports.approve');

                Route::get('/manager/social-accounts', [SeedingManagerSocialAccountsController::class, 'index'])
                    ->name('seeding.manager.social-accounts.index');
                Route::post('/manager/social-accounts', [SeedingManagerSocialAccountsController::class, 'store'])
                    ->name('seeding.manager.social-accounts.store');
                Route::put('/manager/social-accounts/{accountId}', [SeedingManagerSocialAccountsController::class, 'update'])
                    ->whereNumber('accountId')
                    ->name('seeding.manager.social-accounts.update');
                Route::post('/manager/social-accounts/{accountId}/lock', [SeedingManagerSocialAccountsController::class, 'lock'])
                    ->whereNumber('accountId')
                    ->name('seeding.manager.social-accounts.lock');
                Route::post('/manager/social-accounts/{accountId}/unlock', [SeedingManagerSocialAccountsController::class, 'unlock'])
                    ->whereNumber('accountId')
                    ->name('seeding.manager.social-accounts.unlock');
                Route::delete('/manager/social-accounts/{accountId}', [SeedingManagerSocialAccountsController::class, 'destroy'])
                    ->whereNumber('accountId')
                    ->name('seeding.manager.social-accounts.destroy');
                Route::post('/manager/social-accounts/{accountId}/copy-username', [SeedingManagerSocialAccountsController::class, 'copyUsername'])
                    ->whereNumber('accountId')
                    ->name('seeding.manager.social-accounts.copy-username');
                Route::post('/manager/social-accounts/{accountId}/copy-password', [SeedingManagerSocialAccountsController::class, 'copyPassword'])
                    ->whereNumber('accountId')
                    ->name('seeding.manager.social-accounts.copy-password');

                Route::get('/website-share', [WebsiteShareFeedController::class, 'index'])
                    ->name('seeding.website-share.index');
                Route::post('/website-share/{jobId}/generate', [WebsiteShareFeedController::class, 'generate'])
                    ->whereNumber('jobId')
                    ->name('seeding.website-share.generate');
                Route::put('/website-share/{jobId}/targets/{targetId}/content', [WebsiteShareFeedController::class, 'updateTargetContent'])
                    ->whereNumber('jobId')
                    ->whereNumber('targetId')
                    ->name('seeding.website-share.target-content');
                Route::post('/website-share/{jobId}/content', [WebsiteShareFeedController::class, 'updateContent'])
                    ->whereNumber('jobId')
                    ->name('seeding.website-share.content');
                Route::post('/website-share/{jobId}/report', [WebsiteShareFeedController::class, 'report'])
                    ->whereNumber('jobId')
                    ->name('seeding.website-share.report');
            });

        // Legacy site-scoped CRUD retired — JSON 410 only (no Livewire/Filament toast).
        Route::middleware($middleware)
            ->prefix('api/seeding/topics')
            ->group(function (): void {
                Route::any('/{any?}', [SeedingTopicController::class, 'gone'])
                    ->where('any', '.*')
                    ->name('seeding.topics.legacy');
            });

        Route::middleware($middleware)
            ->prefix('api/seo/seeding-topics')
            ->group(function (): void {
                Route::any('/{any?}', [SeedingTopicController::class, 'gone'])
                    ->where('any', '.*')
                    ->name('seo.seeding-topics.legacy');
            });
    }

    /**
     * Old SEO-hosted Seeding UI paths → canonical /seeding (query string preserved).
     */
    private function registerLegacyUiRedirects(): void
    {
        $redirect = static function () {
            $qs = request()->getQueryString();

            return redirect('/seeding'.($qs !== null && $qs !== '' ? '?'.$qs : ''));
        };

        Route::middleware(['web', 'auth', \App\Http\Middleware\EnsureActiveMemberAccess::class])
            ->group(function () use ($redirect): void {
                Route::get('/seo/seeding-topics', $redirect)
                    ->name('seeding.legacy.seo-main.topics');
                Route::get('/seo/seeding-topic-manage', $redirect)
                    ->name('seeding.legacy.seo-main.manage');
                Route::get('/seo/{connection_hash}/seeding-topics', $redirect)
                    ->where(['connection_hash' => '[a-zA-Z0-9]{32,64}'])
                    ->name('seeding.legacy.seo-hash.topics');
                Route::get('/seo/{connection_hash}/seeding-topic-manage', $redirect)
                    ->where(['connection_hash' => '[a-zA-Z0-9]{32,64}'])
                    ->name('seeding.legacy.seo-hash.manage');
            });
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
        $path = dirname(__DIR__).DIRECTORY_SEPARATOR.'addon.json';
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
