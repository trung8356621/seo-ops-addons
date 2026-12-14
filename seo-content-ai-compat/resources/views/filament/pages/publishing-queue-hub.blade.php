@php
    /** @var \Omnichannel\Addons\Publishing\Filament\Pages\PublishingQueueHub $this */
    $payload = $this->queuePayload;
    $stats = $payload['stats'] ?? [];
    $rows = $payload['rows'] ?? [];
    $active = $this->stateFilter;
    $hasActiveFilters = trim((string) $this->search) !== '' || trim((string) $this->stateFilter) !== '';
    $health = $this->queueHealth;
    $tz = $this->timezoneLabel;
    $cadencePreview = $this->cadencePreview;
    $stuckCount = (int) ($health['stuck_publishing'] ?? 0);
    $recoverableStuck = max($stuckCount, count($this->stuckPublishingIds));
    $kpiCards = [
        ['key' => 'unscheduled', 'card' => 'unscheduled', 'filter' => 'unscheduled', 'label' => __('Not scheduled yet'), 'hint' => __('In the queue, there is no schedule yet'), 'value' => (int) ($stats['unscheduled'] ?? 0)],
        ['key' => 'scheduled', 'card' => 'scheduled', 'filter' => 'scheduled', 'label' => __('Scheduled'), 'hint' => __('Wait until posting time'), 'value' => (int) ($stats['scheduled'] ?? 0)],
        ['key' => 'awaiting_delivery', 'card' => 'scheduled', 'filter' => 'awaiting_delivery', 'label' => __('Preparing'), 'hint' => __('Request sent, waiting for start'), 'value' => (int) ($stats['awaiting_delivery'] ?? $stats['awaiting_worker'] ?? 0)],
        ['key' => 'publishing', 'card' => 'publishing', 'filter' => 'publishing', 'label' => __('Publishing'), 'hint' => __('Publishing to WordPress'), 'value' => (int) ($stats['publishing'] ?? 0)],
        ['key' => 'retry_wait', 'card' => 'retry_wait', 'filter' => 'retry_wait', 'label' => __('Try again later'), 'hint' => __('Wait for auto retry'), 'value' => (int) ($stats['retry_wait'] ?? 0)],
        ['key' => 'published', 'card' => 'published', 'filter' => 'published', 'label' => __('Published'), 'hint' => __('WordPress confirmed'), 'value' => (int) ($stats['published'] ?? 0)],
        ['key' => 'failed', 'card' => 'failed', 'filter' => 'failed', 'label' => __('Unable to publish'), 'hint' => __('End of trial/error'), 'value' => (int) ($stats['failed'] ?? 0)],
        ['key' => 'needs_attention', 'card' => 'failed', 'filter' => 'needs_attention', 'label' => __('Needs processing'), 'hint' => __('State is unpredictable'), 'value' => (int) ($stats['needs_attention'] ?? 0)],
    ];
    $kpiCards = array_values(array_filter(
        $kpiCards,
        static fn (array $c): bool => $c['key'] !== 'needs_attention' || (int) $c['value'] > 0,
    ));
    $projectedSum = (int) ($stats['projected_sum'] ?? 0);
    $queueTotal = (int) ($stats['total'] ?? 0);
    $invariantOk = ($stats['invariant_ok'] ?? true) === true;
@endphp

<x-filament-panels::page>
    <div
        class="space-y-4"
        x-data="{
            openNeedsReviewArticle(taskId, isNeedsReview, url) {
                // No-op navigate — real anchors open Edit Article in a new tab.
            },
            claimNeedsReviewArticle(taskId, isNeedsReview) {
                // Publishing Queue has no Needs Review claim flow.
            },
            isRowProcessing(tid) {
                return !!$store.pqOpsUi?.isRowProcessing(tid);
            },
            rowProcessingKind(tid) {
                return $store.pqOpsUi?.rowProcessingKind(tid) || null;
            },
            beginRowProcessing(tid, kind) {
                $store.pqOpsUi?.beginRowProcessing(tid, kind);
            },
            clearRowProcessing(tid) {
                $store.pqOpsUi?.clearRowProcessing(tid);
            },
            ensurePqStore() {
                const Alpine = window.Alpine;
                if (! Alpine || typeof Alpine.store !== 'function') {
                    return null;
                }
                try {
                    const existing = Alpine.store('pqOpsUi');
                    if (existing && typeof existing.beginRowProcessing === 'function') {
                        return existing;
                    }
                } catch (e) {}
                const store = {
                    processingRows: {},
                    beginRowProcessing(tid, kind) {
                        const id = Number(tid || 0);
                        if (id <= 0) return;
                        this.processingRows = { ...(this.processingRows || {}), [id]: String(kind || 'publishing') };
                    },
                    clearRowProcessing(tid) {
                        const id = Number(tid || 0);
                        if (id <= 0) return;
                        const next = { ...(this.processingRows || {}) };
                        delete next[id];
                        this.processingRows = next;
                    },
                    isRowProcessing(tid) { return !! this.processingRows?.[Number(tid || 0)]; },
                    rowProcessingKind(tid) { return this.processingRows?.[Number(tid || 0)] || null; },
                };
                Alpine.store('pqOpsUi', store);
                return store;
            },
            init() {
                this.ensurePqStore();
                const componentId = $wire.__instance?.id;
                if (! window.Livewire || typeof window.Livewire.hook !== 'function' || ! componentId) {
                    return;
                }
                window.Livewire.hook('commit', ({ component, commit, succeed }) => {
                    if (component.id !== componentId) {
                        return;
                    }
                    const methods = (commit?.calls || []).map((call) => String(call.method || ''));
                    if (methods.length === 0 || methods.every((name) => name === 'refreshQueueHealth')) {
                        return;
                    }
                    succeed(() => {
                        queueMicrotask(() => {
                            const store = $store.pqOpsUi;
                            if (! store) {
                                return;
                            }
                            const pending = ($wire.pendingTaskIds || []).map((id) => Number(id)).filter((id) => id > 0);
                            if (pending.length === 0) {
                                store.processingRows = {};
                                return;
                            }
                            const next = {};
                            pending.forEach((id) => {
                                next[id] = store.processingRows?.[id] || 'publishing';
                            });
                            store.processingRows = next;
                        });
                    });
                });
            },
        }"
        x-on:cp-ops-row-processing.window="beginRowProcessing(($event.detail || {}).taskId, ($event.detail || {}).kind)"
        x-on:cp-ops-row-processing-clear.window="clearRowProcessing(($event.detail || {}).taskId)"
        x-on:visibilitychange.window="$wire.refreshQueueHealth()"
        wire:poll.30s="refreshQueueHealth"
    >
        <div class="flex flex-wrap items-center gap-2">
            <span
                class="inline-flex items-center gap-1 rounded-full border border-gray-200 bg-gray-50 px-2.5 py-1 text-[11px] font-medium text-gray-700 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200"
                title="{{ __('seo-content-ai::filament.projects.publishing_queue_timezone_tooltip') }}"
            >
                <x-filament::icon icon="heroicon-o-clock" class="h-3.5 w-3.5" />
                {{ $tz }}
                @if ($this->dateTimeSettingsUrl)
                    <a href="{{ $this->dateTimeSettingsUrl }}" class="ml-1 text-primary-700 underline dark:text-primary-300" wire:navigate>
                        {{ __('seo-content-ai::filament.projects.publishing_queue_timezone_settings') }}
                    </a>
                @endif
            </span>

            <button type="button" wire:click="refreshQueueHealth" class="ml-auto text-xs font-semibold text-primary-700 hover:underline dark:text-primary-300">
                Refresh
            </button>
        </div>

        {{-- Queue health --}}
        <div class="flex flex-wrap items-center gap-3 rounded-lg border border-gray-200 bg-white px-3 py-2 text-xs dark:border-gray-700 dark:bg-gray-900">
            @if (($health['runner_status'] ?? '') === 'connection_failed')
                <span class="inline-flex items-center gap-1 font-medium text-danger-700 dark:text-danger-400">
                    <span class="h-2 w-2 rounded-full bg-danger-500"></span>
                    {{ $health['runner_status_label'] ?? 'Publishing connection failed' }}
                </span>
            @elseif (! empty($health['runner_healthy']))
                <span class="inline-flex items-center gap-1 font-medium text-success-700 dark:text-success-400">
                    <span class="h-2 w-2 rounded-full bg-success-500"></span>
                    {{ $health['runner_status_label'] ?? 'Runner healthy' }}
                </span>
            @else
                <span class="inline-flex items-center gap-1 font-medium text-warning-700 dark:text-warning-400">
                    <span class="h-2 w-2 rounded-full bg-warning-500"></span>
                    {{ $health['runner_status_label'] ?? 'Runner stale / unavailable' }}
                </span>
            @endif
            <span class="text-gray-600 dark:text-gray-300">
                @if ($health['runner_last_ran_minutes_ago'] !== null)
                    {{ __('seo-content-ai::filament.projects.health_last_ran_minutes', ['minutes' => (int) $health['runner_last_ran_minutes_ago']]) }}
                @else
                    {{ __('seo-content-ai::filament.projects.health_runner_never') }}
                @endif
            </span>
            @if ($recoverableStuck > 0)
                <span class="font-semibold text-danger-700 dark:text-danger-400">Stuck Publishing: {{ $recoverableStuck }}</span>
            @endif
            <span class="text-gray-500">{{ __('seo-content-ai::filament.projects.publishing_queue_system_tz_note', ['tz' => $tz]) }}</span>
        </div>

        <x-seo-content-ai::content-project-summary-cards
            :cards="$kpiCards"
            :active="$active"
            wire-method="applyStateFilter"
            aria-label="Publishing Queue summary"
            loading-targets="applyStateFilter,clearFilters,applySearch,clearSearch,search,stateFilter"
        />
        @unless ($invariantOk)
            <div class="rounded-lg border border-danger-300 bg-danger-50 px-3 py-2 text-xs text-danger-800 dark:border-danger-500/40 dark:bg-danger-500/10 dark:text-danger-200" role="alert">
                Count invariant lệch: queue={{ $queueTotal }}, projected={{ $projectedSum }}. Kiểm tra tab Cần xử lý.
            </div>
        @endunless

        <div>
            @if ($this->bulkRunning && count($this->pendingTaskIds) > 0)
                <div class="mb-2 inline-flex items-center gap-2 rounded-lg border border-primary-200 bg-primary-50 px-3 py-1.5 text-xs font-medium text-primary-800 dark:border-primary-500/40 dark:bg-primary-500/10 dark:text-primary-200" role="status" aria-live="polite">
                    <svg class="h-3.5 w-3.5 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/></svg>
                    {{ __('seo-content-ai::filament.projects.publishing_queue_bulk_updating', ['count' => count($this->pendingTaskIds)]) }}
                </div>
            @endif
            <x-seo-content-ai::content-project-filter-toolbar variant="publishing_queue" />

            {{-- Quick Actions — system policy: Urgent = 1 bài / 5 phút, Normal = 1 bài / ngày. Scoped to current project, scope, and filter. --}}
            <div class="mt-3 flex flex-wrap items-stretch gap-2" data-pq-cadence-panel>
                @foreach ([
                    'urgent' => ['label' => 'Đăng gấp', 'hint' => 'Mỗi 5 phút một bài', 'icon' => 'heroicon-o-bolt'],
                    'normal' => ['label' => 'Đăng bình thường', 'hint' => 'Mỗi ngày một bài', 'icon' => 'heroicon-o-calendar-days'],
                ] as $cadenceMode => $cadence)
                    @php
                        $cp = $cadencePreview[$cadenceMode] ?? ['eligible' => 0, 'blocked_error' => 0, 'unpublished_total' => 0, 'last_publish_at' => null];
                        $cpEligible = (int) ($cp['eligible'] ?? 0);
                        $cpBlocked = (int) ($cp['blocked_error'] ?? 0);
                        $cpUnpublished = (int) ($cp['unpublished_total'] ?? $cpEligible);
                        $cpEta = ! empty($cp['last_publish_at']) ? \Omnichannel\Addons\Content\Support\SystemDateTime::formatDateTime($cp['last_publish_at']) : '—';
                    @endphp
                    <div class="flex min-w-[16rem] flex-1 items-center gap-3 rounded-lg border border-gray-200 bg-white px-3 py-2 dark:border-gray-700 dark:bg-gray-900">
                        <x-filament::icon :icon="$cadence['icon']" class="h-5 w-5 shrink-0 text-primary-600 dark:text-primary-400" />
                        <div class="min-w-0 flex-1 text-xs">
                            <p class="text-sm font-semibold text-gray-800 dark:text-gray-100">{{ $cadence['label'] }} <span class="font-normal text-gray-500">· {{ $cadence['hint'] }}</span></p>
                            <p class="text-gray-600 dark:text-gray-300">
                                Chưa xuất bản: <strong>{{ $cpUnpublished }}</strong> · Có thể lên lịch: <strong>{{ $cpEligible }}</strong>@if ($cpBlocked > 0) · Bị chặn lỗi: <strong class="text-danger-600 dark:text-danger-400">{{ $cpBlocked }}</strong>@endif · Dự kiến xong: <strong>{{ $cpEta }}</strong>
                            </p>
                        </div>
                        <button
                            type="button"
                            class="fi-btn fi-btn-color-primary fi-size-sm shrink-0"
                            wire:click="scheduleProjectCadence('{{ $cadenceMode }}')"
                            wire:confirm="{{ $cadence['label'] }} {{ $cpEligible }} bài đủ điều kiện ({{ mb_strtolower($cadence['hint']) }}). Dự kiến hoàn thành: {{ $cpEta }} ({{ $tz }}). Tiếp tục?"
                            wire:loading.attr="disabled"
                            wire:target="scheduleProjectCadence"
                            @disabled($cpEligible === 0)
                        >Áp dụng</button>
                    </div>
                @endforeach
            </div>
        </div>

        <x-seo-content-ai::content-project-items-list
            variant="publishing_queue"
            :rows="$rows"
            :has-active-filters="$hasActiveFilters"
            :show-checkbox="false"
            :use-row-visibility="false"
            :pending-task-ids="$this->pendingTaskIds"
            :pending-phase="$this->pendingPhase"
        />

    </div>

    <x-seo-content-ai::content-project-ops-styles />
</x-filament-panels::page>
