<x-filament-panels::page>
    @php
        $origin = request()->getSchemeAndHttpHost();
        $workspace = $this->workspacePayload();
    @endphp
    <div
        id="agent-workspace-root"
        class="agent-workspace-root"
        data-workspace="{{ json_encode($workspace, JSON_UNESCAPED_UNICODE) }}"
        data-projects-url="{{ $origin }}/agent-runtime/projects"
        data-turn-url="{{ $origin }}/agent-runtime/turns"
        data-threads-url="{{ $origin }}/agent-runtime/threads"
        data-copy-url="{{ $origin }}/agent-runtime/model-input"
        data-model-debug-apply-url="{{ $origin }}/agent-runtime/model-debug/apply"
        data-draft-intake-url="{{ $origin }}/agent-runtime/draft-intake"
        data-csrf="{{ csrf_token() }}"
        data-principal-id="{{ auth()->id() ? (string) auth()->id() : '' }}"
    ></div>
    @vite('addons/agent-runtime/resources/js/workspace/main.jsx', 'build-agent')
</x-filament-panels::page>
