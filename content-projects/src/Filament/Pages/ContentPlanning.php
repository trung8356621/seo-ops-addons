<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Filament\Pages;

use Illuminate\Contracts\Support\Htmlable;
use Omnichannel\Addons\Content\Filament\Resources\ArticleResource;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource;
use Omnichannel\Addons\ContentProjects\Http\Controllers\WebPlanningController;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningFeature;
use Omnichannel\Addons\Seo\Filament\Concerns\HidesFilamentPageHeader;
use Omnichannel\Addons\Seo\Filament\Pages\SeoPanelPage;

/** Month planning for the Manager: Prepare status → month plan → Ideas → staff → partial hand-over to Content Projects. */
final class ContentPlanning extends SeoPanelPage
{
    use HidesFilamentPageHeader;

    protected static ?string $slug = 'content-projects/planning';

    protected static bool $shouldRegisterNavigation = false;

    protected static string $view = 'seo-content-ai::filament.pages.content-planning';

    public static function canAccess(): bool
    {
        return PlanningFeature::enabled() && WebPlanningController::allows(auth()->user());
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    public function getTitle(): string|Htmlable
    {
        return (string) __('seo-content-ai::filament.nav.planning');
    }

    /** @return array<string, string> */
    public function appProps(): array
    {
        return [
            'api' => url('/api/seo/manager'),
            'project_url' => SeoProjectResource::getUrl('view', ['record' => '__ID__']),
            'projects_url' => SeoProjectResource::getUrl(),
            'article_url' => ArticleResource::getUrl('edit', ['record' => '__ID__']),
        ];
    }
}
