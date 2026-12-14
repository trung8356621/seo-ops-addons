@props([
    'rows' => [],
    'variant' => 'content_project',
    'hasActiveFilters' => false,
    'showCheckbox' => true,
    'emptyClearWire' => 'clearFilters',
    'useRowVisibility' => null,
    'selectedIds' => [],
    'pendingTaskIds' => [],
    'pendingPhase' => null,
])

@php
    $isPublishingQueue = $variant === 'publishing_queue';
    $showCheckbox = $isPublishingQueue ? false : (bool) $showCheckbox;
    // CP ops has client-side optimistic row exit (isRowVisible() in the page's Alpine
    // root); the Publishing Queue hub does not implement that state. Callers may pass
    // `useRowVisibility` explicitly; otherwise it defaults by variant.
    $useRowVisibility = $useRowVisibility ?? ! $isPublishingQueue;
    $selectedIdList = array_map('intval', is_array($selectedIds) ? $selectedIds : []);
    $pendingIdList = array_map('intval', is_array($pendingTaskIds) ? $pendingTaskIds : []);
    $pageIds = array_values(array_filter(array_map(
        static fn ($r): int => (int) ($r['task_id'] ?? 0),
        is_array($rows) ? $rows : [],
    )));
    $pageAllSelected = $pageIds !== [] && count(array_diff($pageIds, $selectedIdList)) === 0;
@endphp

@if (count($rows) === 0)
    <div class="rounded-xl border border-dashed border-gray-300 bg-white px-4 py-12 text-center dark:border-gray-600 dark:bg-gray-900">
        <x-filament::icon icon="heroicon-o-magnifying-glass" class="mx-auto h-8 w-8 text-gray-400" />
        <p class="mt-2 text-sm font-medium text-gray-700 dark:text-gray-200">No items match filters</p>
        @if ($hasActiveFilters)
            <button type="button" wire:click="{{ $emptyClearWire }}" class="mt-3 text-sm font-semibold text-primary-600 hover:underline">Clear filters</button>
        @endif
    </div>
@else
    {{-- Mobile card list --}}
    <div class="cp-ops-mobile-list">
        @foreach ($rows as $row)
            @php $tid = (int) ($row['task_id'] ?? 0); @endphp
            <div
                wire:key="item-m-{{ $tid }}"
                data-ops-row="{{ $tid }}"
                class="cp-ops-mobile-card"
                @if ($useRowVisibility)
                    x-show="isRowVisible({{ $tid }})"
                    x-cloak
                @endif
            >
                <div class="cp-ops-mobile-card__row">
                    <x-seo-content-ai::content-project-item-thumbnail :row="$row" class="mt-0.5" />
                    @if ($showCheckbox)
                        <input
                            type="checkbox"
                            class="mt-1 rounded"
                            value="{{ $tid }}"
                            wire:model.live="selectedTaskIds"
                            aria-label="Select item {{ $tid }}"
                        />
                    @endif
                    <div class="cp-ops-mobile-card__body">
                        <x-seo-content-ai::content-project-item-meta :row="$row" />
                        <div class="cp-ops-mobile-card__badges">
                            @if ($isPublishingQueue)
                                <x-seo-content-ai::content-project-status-badge :badge="$row['publish_badge'] ?? null" />
                            @else
                                <x-seo-content-ai::content-project-status-badge :badge="$row['generation_badge']" />
                                <x-seo-content-ai::content-project-item-ai-mode :row="$row" />
                            @endif
                        </div>
                        @if ($isPublishingQueue)
                            @if (! empty($row['next_retry_line']))
                                <div class="mt-1 text-xs font-medium whitespace-normal break-words text-warning-700 dark:text-warning-300">{{ $row['next_retry_line'] }}</div>
                            @endif
                            @if (! empty($row['friendly_error_message']))
                                <div class="mt-0.5 text-xs whitespace-normal break-words {{ ($row['publish_state'] ?? '') === 'retry_wait' ? 'text-warning-700 dark:text-warning-300' : 'text-danger-600 dark:text-danger-400' }}">{{ $row['friendly_error_message'] }}</div>
                            @endif
                        @elseif (! empty($row['runtime_detail']))
                            <div class="cp-ops-step" title="{{ $row['runtime_warning'] ?? $row['runtime_detail'] }}">{{ $row['runtime_detail'] }}</div>
                        @endif
                        <div class="cp-ops-mobile-card__meta">
                            <span x-show="typeof isRowProcessing === 'function' && isRowProcessing({{ $tid }})" x-cloak class="inline-flex items-center gap-1.5">
                                <svg class="h-3 w-3 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/></svg>
                                {{ __('seo-content-ai::filament.projects.publishing_queue_pending_processing') }}
                            </span>
                            <span x-show="typeof isRowProcessing !== 'function' || ! isRowProcessing({{ $tid }})">
                                @if (! empty($row['is_activity_processing']) || ! empty($row['is_genuinely_running']))
                                    <span class="inline-flex items-center gap-1.5">
                                        <svg class="h-3 w-3 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/></svg>
                                        {{ ($row['runtime_time_label'] ?? '') ?: __('seo-content-ai::filament.projects.publishing_queue_pending_processing') }}
                                    </span>
                                @else
                                    {{ $row['last_activity'] ?? '' }}
                                @endif
                            </span>
                            @if (! $isPublishingQueue)
                                <span class="tabular-nums" title="{{ __('seo-content-ai::filament.projects.ops_col_word_count') }}">
                                    {{ \Omnichannel\Addons\Content\Support\ArticleBodyWordCounter::format(
                                        isset($row['word_count']) && is_numeric($row['word_count'])
                                            ? (int) $row['word_count']
                                            : null
                                    ) }}
                                </span>
                                <x-seo-content-ai::content-project-keyword-cell :row="$row" />
                            @endif
                        </div>
                    </div>
                    @if ($isPublishingQueue)
                        <x-seo-content-ai::publishing-queue-item-actions-menu :row="$row" />
                    @else
                        <x-seo-content-ai::content-project-item-actions-menu :row="$row" />
                    @endif
                </div>
            </div>
        @endforeach
    </div>

    {{-- Desktop table --}}
    <div class="cp-ops-table-wrap">
        <div class="cp-ops-table-scroll">
            <table class="cp-ops-table">
                <thead>
                    <tr>
                        @if ($showCheckbox)
                            <th class="cp-ops-col-check" scope="col">
                                <span class="sr-only">Select</span>
                            </th>
                        @endif
                        <th class="cp-ops-col-thumb" scope="col">
                            <span class="sr-only">{{ __('seo-content-ai::filament.projects.ops_col_thumbnail') }}</span>
                        </th>
                        <th class="cp-ops-col-item" scope="col">Item</th>
                        <th class="cp-ops-col-domain" scope="col">{{ __('seo-content-ai::filament.projects.ops_col_domain') }}</th>
                        @if ($isPublishingQueue)
                            <th class="cp-ops-col-gen" scope="col">Publish state</th>
                            <th class="cp-ops-col-life" scope="col">Schedule</th>
                        @else
                            <th class="cp-ops-col-keywords" scope="col">{{ __('seo-content-ai::filament.projects.ops_col_keywords') }}</th>
                            <th class="cp-ops-col-words" scope="col">{{ __('seo-content-ai::filament.projects.ops_col_word_count') }}</th>
                            <th class="cp-ops-col-workflow" scope="col">{{ __('seo-content-ai::filament.projects.ops_col_workflow') }}</th>
                            <th class="cp-ops-col-ai-mode" scope="col">AI MODE</th>
                        @endif
                        <th class="cp-ops-col-activity" scope="col">Last activity</th>
                        <th class="cp-ops-col-actions" scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        @php
                            $tid = (int) ($row['task_id'] ?? 0);
                            $rowPending = in_array($tid, $pendingIdList, true);
                            $rowPendingPhase = $rowPending ? ($pendingPhase ?: 'updating') : null;
                            $serverActivityProcessing = $rowPending
                                || ! empty($row['is_activity_processing'])
                                || ! empty($row['is_genuinely_running']);
                            $runtimeDetail = trim((string) ($row['runtime_detail'] ?? ''));
                            $runtimeTimeLabel = trim((string) ($row['runtime_time_label'] ?? ''));
                        @endphp
                        <tr
                            wire:key="item-{{ $tid }}"
                            data-ops-row="{{ $tid }}"
                            @class([
                                'is-even' => $loop->even,
                                'cp-ops-row--pending' => $rowPending,
                                'cp-ops-row--running' => ! empty($row['is_genuinely_running']),
                            ])
                            @if ($rowPending) aria-busy="true" @endif
                            @if ($useRowVisibility)
                                x-show="isRowVisible({{ $tid }})"
                            @endif
                        >
                            @if ($showCheckbox)
                                <td>
                                    <input
                                        type="checkbox"
                                        class="rounded"
                                        value="{{ $tid }}"
                                        wire:model.live="selectedTaskIds"
                                        @disabled($rowPending)
                                        aria-label="Select item {{ $tid }}"
                                    />
                                </td>
                            @endif
                            <td>
                                <x-seo-content-ai::content-project-item-thumbnail :row="$row" />
                            </td>
                            <td>
                                <x-seo-content-ai::content-project-item-meta :row="$row" />
                            </td>
                            <td class="cp-ops-muted cp-ops-col-domain">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span>{{ $row['domain'] ?? '—' }}</span>
                                    @if ($isPublishingQueue && ! empty($row['site_health']) && ($row['site_health']['status'] ?? 'healthy') !== 'healthy')
                                        @php
                                            $shStatus = (string) ($row['site_health']['status'] ?? 'degraded');
                                            $shLabel = (string) ($row['site_health']['label'] ?? 'Degraded');
                                            $shClass = match ($shStatus) {
                                                'unreachable', 'down', 'action_required' => 'bg-danger-100 text-danger-800 dark:bg-danger-900/60 dark:text-danger-200',
                                                'recovering' => 'bg-info-100 text-info-800 dark:bg-info-900/60 dark:text-info-200',
                                                default => 'bg-warning-100 text-warning-800 dark:bg-warning-900/60 dark:text-warning-200',
                                            };
                                        @endphp
                                        <span
                                            class="inline-flex items-center rounded-full px-1.5 py-0.5 text-[10px] font-semibold {{ $shClass }}"
                                            title="{{ ($row['site_health']['error_code'] ?? '').' — '.($row['site_health']['reason'] ?? '') }}"
                                            data-pq-domain-health-badge
                                        >{{ $shLabel }}</span>
                                    @endif
                                </div>
                            </td>
                            @if ($isPublishingQueue)
                                <td>
                                    <div class="cp-ops-status-cell" aria-live="polite">
                                        @if ($rowPending && $rowPendingPhase === 'updating')
                                            <span class="inline-flex items-center gap-1.5 text-xs font-medium text-primary-700 dark:text-primary-300">
                                                <svg class="h-3.5 w-3.5 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/></svg>
                                                {{ __('seo-content-ai::filament.projects.publishing_queue_pending_updating') }}
                                            </span>
                                        @elseif ($rowPending && $rowPendingPhase === 'accepted')
                                            <span class="inline-flex items-center gap-1.5 text-xs font-medium text-primary-700 dark:text-primary-300">
                                                <svg class="h-3.5 w-3.5 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/></svg>
                                                {{ __('seo-content-ai::filament.projects.publishing_queue_pending_sending') }}
                                            </span>
                                        @else
                                            <x-seo-content-ai::content-project-status-badge :badge="$row['publish_badge'] ?? null" />
                                        @endif
                                    </div>
                                    @if (! $rowPending)
                                        @php
                                            $pqState = (string) ($row['publish_state'] ?? '');
                                            $pqRetryLine = trim((string) ($row['next_retry_line'] ?? ''));
                                            $pqFriendlyErr = trim((string) ($row['friendly_error_message'] ?? ''));
                                            $pqTechErr = trim((string) ($row['technical_error_detail'] ?? $row['last_publish_error_message'] ?? $row['last_publish_error'] ?? ''));
                                            $pqDetail = trim((string) ($row['publish_status_detail'] ?? ''));
                                            $isRetryWarning = $pqState === 'retry_wait';
                                        @endphp
                                        @if ($pqRetryLine !== '')
                                            <div class="mt-1 text-xs font-medium whitespace-normal break-words text-warning-700 dark:text-warning-300">{{ $pqRetryLine }}</div>
                                        @endif
                                        @if ($pqFriendlyErr !== '')
                                            <div
                                                @class([
                                                    'mt-0.5 text-xs whitespace-normal break-words',
                                                    'text-warning-700 dark:text-warning-300' => $isRetryWarning,
                                                    'text-danger-600 dark:text-danger-400' => ! $isRetryWarning && in_array($pqState, ['failed', 'needs_attention'], true),
                                                    'text-gray-600 dark:text-gray-300' => ! $isRetryWarning && ! in_array($pqState, ['failed', 'needs_attention'], true),
                                                ])
                                                @if ($pqTechErr !== '') title="{{ $pqTechErr }}" @endif
                                            >{{ $pqFriendlyErr }}</div>
                                        @elseif ($pqRetryLine === '' && $pqDetail !== '')
                                            <div class="mt-1 text-xs whitespace-normal break-words text-gray-600 dark:text-gray-300" @if ($pqTechErr !== '') title="{{ $pqTechErr }}" @endif>{{ $pqDetail }}</div>
                                        @endif
                                    @endif
                                </td>
                                <td class="cp-ops-muted">
                                    @if (! empty($row['scheduled_at_date']))
                                        <div class="cp-ops-schedule-cell" @if (! empty($row['scheduled_utc_debug'])) title="UTC: {{ $row['scheduled_utc_debug'] }}" @endif>
                                            <div>{{ $row['scheduled_at_date'] }}</div>
                                            <div>{{ $row['scheduled_at_time'] }}</div>
                                        </div>
                                    @else
                                        {{ $row['scheduled_at'] ?? '—' }}
                                    @endif
                                </td>
                            @else
                                <td class="cp-ops-kw">
                                    <x-seo-content-ai::content-project-keyword-cell :row="$row" />
                                </td>
                                <td class="cp-ops-col-words tabular-nums">
                                    {{ \Omnichannel\Addons\Content\Support\ArticleBodyWordCounter::format(
                                        isset($row['word_count']) && is_numeric($row['word_count'])
                                            ? (int) $row['word_count']
                                            : null
                                    ) }}
                                </td>
                                <td class="cp-ops-col-workflow">
                                    <div
                                        x-show="typeof isRowProcessing === 'function' && isRowProcessing({{ $tid }}) && rowProcessingKind({{ $tid }}) === 'generation'"
                                        x-cloak
                                        class="flex flex-col items-start gap-1"
                                    >
                                        <x-seo-content-ai::content-project-status-badge :badge="\Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectStatusBadgePresenter::generation('writing', 'running')" />
                                    </div>
                                    <div
                                        x-show="typeof isRowProcessing !== 'function' || ! isRowProcessing({{ $tid }}) || rowProcessingKind({{ $tid }}) !== 'generation'"
                                        class="flex flex-col items-start gap-1"
                                    >
                                        <x-seo-content-ai::content-project-status-badge :badge="$row['generation_badge']" />
                                    </div>
                                    @if ($runtimeDetail !== '')
                                        <div class="cp-ops-step" title="{{ $row['runtime_warning'] ?? $runtimeDetail }}">{{ $runtimeDetail }}</div>
                                    @elseif (! empty($row['current_step']) && in_array($row['generation_badge']['key'] ?? '', ['running', 'failed'], true))
                                        <div class="cp-ops-step" title="{{ $row['current_step'] }}">{{ $row['current_step'] }}</div>
                                    @endif
                                </td>
                                <td class="cp-ops-col-ai-mode">
                                    <x-seo-content-ai::content-project-item-ai-mode :row="$row" />
                                </td>
                            @endif
                            <td class="cp-ops-muted" title="{{ $row['last_activity_full'] ?? '' }}">
                                <span
                                    x-show="typeof isRowProcessing === 'function' && isRowProcessing({{ $tid }})"
                                    x-cloak
                                    class="inline-flex items-center gap-1.5"
                                >
                                    <svg class="h-3 w-3 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/></svg>
                                    {{ __('seo-content-ai::filament.projects.publishing_queue_pending_processing') }}
                                </span>
                                <span x-show="typeof isRowProcessing !== 'function' || ! isRowProcessing({{ $tid }})">
                                @if ($serverActivityProcessing && ! $rowPending)
                                    <span class="inline-flex items-center gap-1.5">
                                        <svg class="h-3 w-3 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/></svg>
                                        {{ $runtimeTimeLabel !== '' ? $runtimeTimeLabel : __('seo-content-ai::filament.projects.publishing_queue_pending_processing') }}
                                    </span>
                                @elseif ($rowPending && $rowPendingPhase === 'updating')
                                    <span class="inline-flex items-center gap-1.5">
                                        <svg class="h-3 w-3 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/></svg>
                                        {{ __('seo-content-ai::filament.projects.publishing_queue_pending_processing') }}
                                    </span>
                                @elseif ($rowPending && $rowPendingPhase === 'accepted')
                                    {{ __('seo-content-ai::filament.projects.publishing_queue_pending_just_started') }}
                                @else
                                    {{ $row['last_activity'] ?? '' }}
                                @endif
                                </span>
                            </td>
                            <td>
                                @if ($isPublishingQueue)
                                    <x-seo-content-ai::publishing-queue-item-actions-menu :row="$row" :disabled="$rowPending" />
                                @else
                                    <x-seo-content-ai::content-project-item-actions-menu :row="$row" />
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif
