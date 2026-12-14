@php
    /** @var \Omnichannel\Addons\Publishing\Filament\Pages\PublishingQueueHub $this */
    $payload = $this->queuePayload;
    $stats = $payload['stats'] ?? [];
    $rows = $payload['rows'] ?? [];
    $siteHealthAlerts = $this->siteHealthAlerts;
    $siteIncidents = $siteHealthAlerts['incidents'] ?? [];
    $siteHealthBySiteId = $siteHealthAlerts['by_site_id'] ?? [];
    if ($siteHealthBySiteId !== []) {
        $rows = array_map(static function (array $row) use ($siteHealthBySiteId): array {
            $sid = (int) ($row['site_id'] ?? 0);
            if ($sid > 0 && isset($siteHealthBySiteId[$sid])) {
                $row['site_health'] = $siteHealthBySiteId[$sid];
            }

            return $row;
        }, $rows);
    }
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

        @if ($siteIncidents !== [])
            <section
                class="rounded-xl border border-amber-300 bg-amber-50/70 p-3 dark:border-amber-700/60 dark:bg-amber-950/30"
                data-pq-site-health-alert
                x-data="{ selectedIncident: null }"
            >
                <div class="mb-2 flex items-center justify-between gap-2">
                    <div class="flex items-center gap-2 text-xs font-semibold text-amber-900 dark:text-amber-200">
                        <x-filament::icon icon="heroicon-o-shield-exclamation" class="h-4 w-4 text-amber-600 dark:text-amber-400" />
                        <span>Cảnh báo sức khỏe website ({{ count($siteIncidents) }})</span>
                    </div>
                    <span class="text-[11px] text-gray-600 dark:text-gray-400">Tổng hợp theo domain · Click vào sự cố để xem bài bị ảnh hưởng</span>
                </div>

                <div class="grid gap-2 md:grid-cols-2">
                    @foreach ($siteIncidents as $incident)
                        @php
                            $st = (string) ($incident['status'] ?? 'degraded');
                            $badgeClass = match ($st) {
                                'unreachable', 'down', 'action_required' => 'bg-danger-100 text-danger-800 dark:bg-danger-900/60 dark:text-danger-200',
                                'recovering' => 'bg-info-100 text-info-800 dark:bg-info-900/60 dark:text-info-200',
                                default => 'bg-warning-100 text-warning-800 dark:bg-warning-900/60 dark:text-warning-200',
                            };
                        @endphp
                        <button
                            type="button"
                            class="flex w-full flex-col gap-1.5 rounded-lg border border-gray-200 bg-white p-3 text-left transition hover:border-primary-400 dark:border-gray-700 dark:bg-gray-900 dark:hover:border-primary-500"
                            @click="selectedIncident = @js($incident)"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="font-semibold text-sm text-gray-900 dark:text-gray-100">{{ $incident['domain'] }}</span>
                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-semibold {{ $badgeClass }}">
                                    {{ $incident['status_label'] }}
                                </span>
                            </div>
                            <p class="text-xs text-gray-700 dark:text-gray-300">
                                <span class="font-mono font-semibold">{{ $incident['error_code'] }}</span> · {{ $incident['reason'] }}
                            </p>
                            <div class="flex flex-wrap gap-x-3 gap-y-1 text-[11px] text-gray-500 dark:text-gray-400">
                                <span>Ảnh hưởng: <strong class="text-gray-800 dark:text-gray-200">{{ (int) ($incident['affected_count'] ?? 0) }} bài</strong></span>
                                <span>Phát hiện: {{ $incident['detected_display'] }}</span>
                                <span>Kiểm tra gần nhất: {{ $incident['last_checked_display'] }}</span>
                                <span>Retry tiếp theo: {{ $incident['next_retry_display'] }}</span>
                            </div>
                            <p class="text-[11px] font-medium text-primary-700 dark:text-primary-300">
                                {{ $incident['recovery_status_label'] }}
                            </p>
                        </button>
                    @endforeach
                </div>

                {{-- Affected articles slide-over --}}
                <div x-show="selectedIncident !== null" x-cloak class="fixed inset-0 z-50" @keydown.escape.window="selectedIncident = null">
                    <div class="absolute inset-0 bg-gray-950/50" @click="selectedIncident = null"></div>
                    <aside class="absolute inset-y-0 right-0 flex w-full max-w-xl flex-col bg-white shadow-2xl dark:bg-gray-900" role="dialog" aria-modal="true">
                        <header class="flex items-start justify-between gap-3 border-b border-gray-200 px-5 py-4 dark:border-gray-700">
                            <div>
                                <p class="text-xs font-semibold uppercase tracking-wide text-amber-700 dark:text-amber-300" x-text="selectedIncident?.status_label"></p>
                                <h2 class="mt-0.5 text-base font-bold text-gray-950 dark:text-white" x-text="selectedIncident?.domain"></h2>
                            </div>
                            <button type="button" class="rounded-lg p-1 text-gray-500 hover:bg-gray-100 dark:hover:bg-gray-800" @click="selectedIncident = null">
                                <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
                            </button>
                        </header>
                        <div class="flex-1 space-y-4 overflow-y-auto px-5 py-4 text-xs">
                            <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-800/60">
                                <p class="font-medium text-gray-900 dark:text-gray-100" x-text="selectedIncident?.reason"></p>
                                <dl class="mt-2 grid grid-cols-2 gap-2 text-[11px] text-gray-600 dark:text-gray-300">
                                    <div><dt class="text-gray-500">Mã lỗi</dt><dd class="font-mono font-semibold" x-text="selectedIncident?.error_code"></dd></div>
                                    <div><dt class="text-gray-500">Số bài ảnh hưởng</dt><dd class="font-semibold" x-text="(selectedIncident?.affected_count ?? 0) + ' bài'"></dd></div>
                                    <div><dt class="text-gray-500">Phát hiện lúc</dt><dd x-text="selectedIncident?.detected_display"></dd></div>
                                    <div><dt class="text-gray-500">Kiểm tra gần nhất</dt><dd x-text="selectedIncident?.last_checked_display"></dd></div>
                                    <div><dt class="text-gray-500">Retry tiếp theo</dt><dd x-text="selectedIncident?.next_retry_display"></dd></div>
                                    <div><dt class="text-gray-500">Phục hồi</dt><dd x-text="selectedIncident?.recovery_status_label"></dd></div>
                                </dl>
                            </div>

                            <div>
                                <h3 class="mb-2 text-xs font-semibold text-gray-900 dark:text-gray-100">Bài viết bị ảnh hưởng</h3>
                                <template x-if="!selectedIncident?.affected_tasks?.length">
                                    <p class="text-gray-500">Không có bài viết nào đang chờ retry hoặc lỗi.</p>
                                </template>
                                <div class="space-y-1.5">
                                    <template x-for="t in (selectedIncident?.affected_tasks || [])" :key="t.task_id">
                                        <div class="flex items-center justify-between gap-2 rounded-lg border border-gray-200 px-3 py-2 dark:border-gray-700">
                                            <div class="min-w-0">
                                                <p class="truncate font-medium text-gray-900 dark:text-gray-100" x-text="t.title"></p>
                                                <p class="truncate text-[11px] text-gray-500" x-text="(t.project_name ? t.project_name + ' · ' : '') + (t.error_code || t.queue_status)"></p>
                                            </div>
                                            <template x-if="t.article_edit_url">
                                                <a :href="t.article_edit_url" target="_blank" rel="noopener noreferrer" class="shrink-0 font-semibold text-primary-600 hover:underline dark:text-primary-400">Mở bài</a>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </div>
                        <footer class="flex items-center justify-end gap-2 border-t border-gray-200 px-5 py-3 dark:border-gray-700">
                            <button
                                type="button"
                                class="fi-btn fi-btn-color-primary fi-size-sm"
                                @click="$wire.probeSiteHealth(Number(selectedIncident.site_id)); selectedIncident = null;"
                            >Kiểm tra lại (read-only)</button>
                        </footer>
                    </aside>
                </div>
            </section>
        @endif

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
