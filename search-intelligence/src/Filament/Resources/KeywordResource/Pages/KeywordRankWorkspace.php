<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Filament\Resources\KeywordResource\Pages;

use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Omnichannel\Addons\SearchIntelligence\Filament\Resources\KeywordResource;
use Omnichannel\Addons\SearchIntelligence\Filament\Resources\KeywordResource\Pages\Concerns\HasKeywordWorkspaceNavigation;
use Omnichannel\Addons\SearchIntelligence\Models\KeywordRankCheckRun;
use Omnichannel\Addons\SearchIntelligence\Models\SeoRankKeywordGroupItem;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordRankCheckService;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordRankComparisonService;
use Omnichannel\Addons\SearchIntelligence\Services\SeoRankKeywordGroupService;
use Omnichannel\Addons\SearchIntelligence\Services\SeoSerpProviderConnectionService;
use Omnichannel\Addons\SearchIntelligence\Support\SerpProviderKeys;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;

/**
 * Rank Check / Comparison on Keywords. Does not depend on Performance Hub UI.
 * Paid dispatch only after explicit confirm. No auto dispatch.
 */
final class KeywordRankWorkspace extends Page
{
    use HasKeywordWorkspaceNavigation;

    protected static string $resource = KeywordResource::class;

    protected static string $view = 'seo-content-ai::filament.resources.keywords.pages.keyword-rank-workspace';

    protected static bool $shouldRegisterNavigation = false;

    public ?int $rankGroupId = null;

    public string $provider = '';

    /** @var list<string> */
    public array $comparisonProviders = [];

    public string $mode = 'rank';

    public bool $confirmPaid = false;

    /** @var array<string, mixed>|null */
    public ?array $preview = null;

    /** @var array<string, mixed>|null */
    public ?array $lastResult = null;

    public ?string $error = null;

    public function mount(): void
    {
        $this->initializeKeywordWorkspaceSiteFilter();
    }

    public static function canAccess(array $parameters = []): bool
    {
        return KeywordResource::canViewAny();
    }

    public function getTitle(): string|Htmlable
    {
        return 'Rank Check';
    }

    protected function getActiveKeywordWorkspaceKey(): string
    {
        return 'rank';
    }

    /** @return list<array<string, mixed>> */
    public function rankGroups(): array
    {
        try {
            return app(SeoRankKeywordGroupService::class)->listOptionsForUser((int) auth()->id());
        } catch (\Throwable $e) {
            $this->error = 'Không đọc được nhóm Rank: '.$e->getMessage();

            return [];
        }
    }

    /** @return list<array{key: string, label: string}> */
    public function providers(): array
    {
        try {
            $tabs = app(SeoSerpProviderConnectionService::class)->tabSourcesForUser((int) auth()->id());

            return array_values(array_map(static fn (array $tab): array => [
                'key' => (string) $tab['key'],
                'label' => (string) ($tab['label'] ?? $tab['key']),
            ], $tabs));
        } catch (\Throwable $e) {
            $this->error = 'Không đọc được SERP provider: '.$e->getMessage();

            return array_map(static fn (string $key): array => ['key' => $key, 'label' => SerpProviderKeys::label($key)], SerpProviderKeys::all());
        }
    }

    public function buildPreview(): void
    {
        $this->error = null;
        $this->lastResult = null;
        $groupId = (int) $this->rankGroupId;
        if ($groupId <= 0) {
            $this->error = 'Chọn Keyword Group trước.';
            $this->preview = null;

            return;
        }
        $group = app(SeoRankKeywordGroupService::class)->findAccessibleGroup($groupId, (int) auth()->id());
        if ($group === null) {
            $this->error = 'Nhóm Rank ngoài phạm vi.';
            $this->preview = null;

            return;
        }
        $count = SeoRankKeywordGroupItem::query()->where('group_id', $groupId)->count();
        $this->preview = [
            'group_id' => $groupId,
            'group_name' => (string) $group->name,
            'keyword_count' => $count,
            'mode' => $this->mode,
            'provider' => $this->provider,
            'comparison_providers' => $this->comparisonProviders,
            'paid' => true,
            'confirm_required' => true,
        ];
    }

    public function confirmDispatch(): void
    {
        $this->error = null;
        if (! SeoAccessControl::canMutateInSeoPanel()) {
            $this->error = 'Không có quyền chạy Rank Check.';

            return;
        }
        if (! $this->confirmPaid) {
            $this->error = 'Cần xác nhận tác vụ có phí trước khi chạy.';

            return;
        }
        if ($this->preview === null) {
            $this->buildPreview();
        }
        if ($this->preview === null) {
            return;
        }
        try {
            if ($this->mode === 'comparison') {
                $providers = $this->comparisonProviders !== [] ? $this->comparisonProviders : array_values(array_filter([$this->provider]));
                $keywordIds = SeoRankKeywordGroupItem::query()->where('group_id', (int) $this->rankGroupId)->pluck('keyword_id')->map(static fn ($id): int => (int) $id)->all();
                $group = app(SeoRankKeywordGroupService::class)->findAccessibleGroup((int) $this->rankGroupId, (int) auth()->id());
                $this->lastResult = app(KeywordRankComparisonService::class)->dispatchComparison(
                    userId: (int) auth()->id(),
                    providers: $providers,
                    keywordIds: $keywordIds,
                    country: $group?->country_code,
                    location: $group?->location,
                    language: $group?->language_code,
                    device: $group?->device,
                    trackedDomain: $group?->target_domain,
                );
            } else {
                if (! SerpProviderKeys::isValid($this->provider)) {
                    throw new \RuntimeException('Chọn SERP provider.');
                }
                $this->lastResult = app(KeywordRankCheckService::class)->dispatchForGroup((int) $this->rankGroupId, (int) auth()->id(), $this->provider);
            }
            $this->confirmPaid = false;
            Notification::make()->title('Đã gửi Rank job')->success()->send();
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
            Notification::make()->title('Rank Check lỗi')->body($e->getMessage())->danger()->send();
        }
    }

    /** @return list<array<string, mixed>> */
    public function recentRuns(): array
    {
        if ((int) $this->rankGroupId <= 0) {
            return [];
        }
        try {
            return KeywordRankCheckRun::query()
                ->where('rank_group_id', (int) $this->rankGroupId)
                ->orderByDesc('id')
                ->limit(10)
                ->get(['id', 'status', 'provider', 'total_keywords', 'processed_keywords', 'failed_keywords', 'started_at', 'completed_at'])
                ->map(static fn ($r): array => $r->toArray())
                ->all();
        } catch (\Throwable $e) {
            $this->error = 'Không đọc được trạng thái job: '.$e->getMessage();

            return [];
        }
    }
}
