<x-filament-panels::page>
    <div
        wire:ignore
        id="content-planning"
        class="ops-planning"
        data-props='@json($this->appProps())'
        data-csrf="{{ csrf_token() }}"
    >
        <p class="muted">Đang tải…</p>
    </div>

    @push('scripts')
        @viteReactRefresh
        @vite(['addons/content-projects/resources/css/content-planning.css', 'addons/content-projects/resources/js/content-planning.jsx'], 'build-projects')
    @endpush
</x-filament-panels::page>
