/**
 * Pure helpers for the Agent Workspace page. No network, no AI: the catalog is
 * server-rendered and availability only finishes the site-dependent state.
 */

export const TYPE_LABELS = {
    analysis: 'Agent phân tích',
    monitoring: 'Agent theo dõi',
    workflow: 'Workflow Agent',
    shortcut: 'Lối tắt',
};

export const STATE_LABELS = {
    available: 'Sẵn sàng',
    needs_site: 'Cần chọn website',
    unauthorized: 'Không có quyền',
    dependency_missing: 'Thiếu năng lực',
};

export function normalizeText(value) {
    return String(value || '')
        .toLowerCase()
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .replace(/đ/g, 'd')
        .trim();
}

/** Finishes server availability with the site chosen in the page. */
export function resolveAvailability(agent, siteId) {
    const base = agent?.availability || { state: 'available', reason: '', missing: [] };
    if (base.state === 'needs_site' && Number(siteId) > 0) {
        return { state: 'available', reason: '', missing: [] };
    }
    const needsSite = Array.isArray(agent?.required_context) && agent.required_context.includes('site');
    if (base.state === 'available' && needsSite && !(Number(siteId) > 0)) {
        return { state: 'needs_site', reason: 'Chọn một website để dùng Agent này.', missing: ['site'] };
    }

    return base;
}

export function matchesQuery(agent, query) {
    const needle = normalizeText(query);
    if (needle === '') {
        return true;
    }
    const haystack = normalizeText([
        agent.name,
        agent.name_vi,
        agent.description,
        ...(agent.catalog_ids || []),
        ...(agent.tasks || []).map((task) => `${task.label} ${task.prompt}`),
        ...(agent.workflows || []).map((flow) => flow.label),
    ].join(' '));

    return needle.split(/\s+/).every((part) => haystack.includes(part));
}

export function filterAgents(agents, { query = '', category = 'all' } = {}) {
    return (agents || []).filter((agent) => (category === 'all' || agent.category === category) && matchesQuery(agent, query));
}

/**
 * Splits agents into usable cards and cards that need setup or permission.
 * Unauthorized agents are hidden unless includeUnauthorized is set.
 */
export function partitionAgents(agents, siteId, { includeUnauthorized = false } = {}) {
    const ready = [];
    const blocked = [];
    for (const agent of agents || []) {
        const availability = resolveAvailability(agent, siteId);
        const row = { ...agent, resolved: availability };
        if (availability.state === 'available') {
            ready.push(row);
        } else if (availability.state !== 'unauthorized' || includeUnauthorized) {
            blocked.push(row);
        }
    }

    return { ready, blocked };
}

export function groupByCategory(agents, categories) {
    const order = new Map((categories || []).map((category, index) => [category.id, index]));
    const groups = new Map();
    for (const agent of agents || []) {
        if (!groups.has(agent.category)) {
            groups.set(agent.category, []);
        }
        groups.get(agent.category).push(agent);
    }

    return [...groups.entries()]
        .sort((a, b) => (order.get(a[0]) ?? 999) - (order.get(b[0]) ?? 999))
        .map(([id, items]) => ({
            id,
            label: (categories || []).find((category) => category.id === id)?.label || id,
            agents: items,
        }));
}

/** Adds the current site to an internal /seo link (same key as DomainContext). */
export function workflowHref(path, siteId) {
    const value = String(path || '');
    if (!value.startsWith('/seo')) {
        return '#';
    }
    if (!(Number(siteId) > 0)) {
        return value;
    }
    const [base, query = ''] = value.split('?');
    const params = new URLSearchParams(query);
    params.delete('domain');
    params.set('site_id', String(Number(siteId)));

    return `${base}?${params.toString()}`;
}

/** Stable preset object for AgentWidget; only analysis/monitoring cards chat. */
export function chatPreset(agent) {
    if (!agent || !['analysis', 'monitoring'].includes(agent.type) || !(agent.tasks || []).length) {
        return null;
    }

    return {
        id: agent.id,
        name: agent.name_vi || agent.name,
        description: agent.description,
        taskLabel: 'Nhiệm vụ của Agent',
        tone: 'blue',
        tasks: agent.tasks.map((task) => ({ id: task.id, label: task.label, prompt: task.prompt })),
    };
}

export function scopeForSite(sites, siteId) {
    const site = (sites || []).find((item) => Number(item.id) === Number(siteId));
    if (!site) {
        return { type: 'global', ref: 'global', label: 'All Sites' };
    }

    return { type: 'site', ref: `site:${site.id}`, siteId: Number(site.id), label: site.domain };
}
