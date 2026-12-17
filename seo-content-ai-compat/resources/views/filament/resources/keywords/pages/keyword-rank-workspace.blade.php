<x-filament-panels::page>
    <div class="space-y-4">
        @include('seo-content-ai::filament.resources.keywords.pages.partials.keyword-workspace-nav', [
            'activeKey' => $this->getActiveKeywordWorkspaceKey(),
            'navItems' => $this->getKeywordWorkspaceNavItems(),
        ])

        <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900 space-y-3">
            <h2 class="text-lg font-semibold">Rank Check và Rank Comparison</h2>
            <p class="text-sm text-gray-600">Chọn nhóm, provider, xem trước, rồi xác nhận. Không tự chạy tác vụ có phí. Không phụ thuộc Performance Hub.</p>

            @if ($error)
                <div class="rounded-lg bg-danger-50 p-3 text-sm text-danger-700">{{ $error }}</div>
            @endif

            <div class="grid gap-3 md:grid-cols-2">
                <label class="text-sm">Chế độ
                    <select wire:model="mode" class="mt-1 w-full rounded-lg border-gray-300">
                        <option value="rank">Rank Check</option>
                        <option value="comparison">Rank Comparison</option>
                    </select>
                </label>
                <label class="text-sm">Keyword Group
                    <select wire:model="rankGroupId" class="mt-1 w-full rounded-lg border-gray-300">
                        <option value="">Chọn nhóm</option>
                        @foreach ($this->rankGroups() as $group)
                            <option value="{{ $group['id'] }}">{{ $group['label'] }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="text-sm">Provider
                    <select wire:model="provider" class="mt-1 w-full rounded-lg border-gray-300">
                        <option value="">Chọn provider</option>
                        @foreach ($this->providers() as $provider)
                            <option value="{{ $provider['key'] }}">{{ $provider['label'] }}</option>
                        @endforeach
                    </select>
                </label>
            </div>

            @if ($mode === 'comparison')
                <div class="text-sm">Provider so sánh
                    <div class="mt-1 flex flex-wrap gap-3">
                        @foreach ($this->providers() as $provider)
                            <label class="inline-flex items-center gap-1">
                                <input type="checkbox" wire:model="comparisonProviders" value="{{ $provider['key'] }}">
                                {{ $provider['label'] }}
                            </label>
                        @endforeach
                    </div>
                </div>
            @endif

            <div class="flex flex-wrap gap-2">
                <button type="button" wire:click="buildPreview" class="rounded-lg bg-gray-800 px-3 py-2 text-sm text-white">Xem trước</button>
            </div>

            @if ($preview)
                <div class="rounded-lg bg-gray-50 p-3 text-sm">
                    <div>Nhóm {{ $preview['group_name'] }} · {{ $preview['keyword_count'] }} keyword · {{ $preview['mode'] }}</div>
                    <label class="mt-2 inline-flex items-center gap-2">
                        <input type="checkbox" wire:model="confirmPaid">
                        Tôi xác nhận chạy tác vụ Rank có phí
                    </label>
                    <div class="mt-2">
                        <button type="button" wire:click="confirmDispatch" class="rounded-lg bg-primary-600 px-3 py-2 text-sm text-white">Xác nhận chạy</button>
                    </div>
                </div>
            @endif

            @if ($lastResult)
                <pre class="overflow-auto rounded-lg bg-gray-50 p-3 text-xs">{{ json_encode($lastResult, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
            @endif

            <div>
                <h3 class="font-medium">Trạng thái job gần đây</h3>
                <ul class="mt-2 text-sm">
                    @forelse ($this->recentRuns() as $run)
                        <li>#{{ $run['id'] }} · {{ $run['status'] }} · {{ $run['provider'] }} · {{ $run['processed_keywords'] }}/{{ $run['total_keywords'] }} · lỗi {{ $run['failed_keywords'] }}</li>
                    @empty
                        <li class="text-gray-500">Chưa có job cho nhóm này.</li>
                    @endforelse
                </ul>
            </div>
        </div>
    </div>
</x-filament-panels::page>
