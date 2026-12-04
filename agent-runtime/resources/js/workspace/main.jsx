import { createRoot } from 'react-dom/client';
import { createElement } from 'react';
import { AgentWorkspace } from './AgentWorkspace.jsx';

function readJson(value) {
    try {
        return value ? JSON.parse(value) : null;
    } catch {
        return null;
    }
}

export function mountAgentWorkspace(root) {
    if (!root || root.dataset.workspaceMounted === '1') {
        return null;
    }
    const workspace = readJson(root.dataset.workspace);
    const endpoints = {
        projectsUrl: root.dataset.projectsUrl,
        turnUrl: root.dataset.turnUrl,
        threadsUrl: root.dataset.threadsUrl,
        copyUrl: root.dataset.copyUrl,
        modelDebugApplyUrl: root.dataset.modelDebugApplyUrl,
        draftIntakeUrl: root.dataset.draftIntakeUrl,
        csrf: root.dataset.csrf || '',
        principalId: root.dataset.principalId || '',
    };
    const reactRoot = createRoot(root);
    if (!workspace) {
        reactRoot.render(createElement('p', { className: 'aw-empty', role: 'alert' }, 'Không tải được danh sách Agent.'));
    } else {
        reactRoot.render(createElement(AgentWorkspace, { workspace, endpoints }));
    }
    root.dataset.workspaceMounted = '1';

    return reactRoot;
}

function boot() {
    mountAgentWorkspace(document.getElementById('agent-workspace-root'));
}

if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
    // Filament SPA navigation replaces the page body.
    document.addEventListener('livewire:navigated', boot);
}
