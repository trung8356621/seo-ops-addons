/**
 * Normalizes host context into a canonical shape:
 * {
 *   appKey: string,
 *   scope: { type: 'global' | 'site', ref: string, siteId?: number, label?: string } | null,
 *   capabilities: string[],
 *   principalId: string,
 *   agent?: { id: string, taskId?: string }  // Agent Workspace history hint only
 * }
 */
export function normalizeHostContext(raw = {}) {
    const appKey = String(raw?.appKey || raw?.app_key || 'standalone');
    const rawScope = raw?.scope;
    let scope = null;

    if (rawScope && typeof rawScope === 'object') {
        const type = String(rawScope.type || 'global').toLowerCase();
        if (type === 'site') {
            let siteId = Number(rawScope.siteId ?? rawScope.site_id ?? 0);
            const ref = String(
                rawScope.ref || rawScope.siteRef || rawScope.site_ref || (siteId > 0 ? `site:${siteId}` : '')
            );
            if ((!siteId || siteId <= 0) && ref.startsWith('site:')) {
                const parsed = Number(ref.slice(5));
                if (Number.isInteger(parsed) && parsed > 0) {
                    siteId = parsed;
                }
            }
            scope = {
                type: 'site',
                ref: ref || (siteId > 0 ? `site:${siteId}` : ''),
                siteId: siteId > 0 ? siteId : undefined,
                label: rawScope.label || rawScope.domain || ref || (siteId > 0 ? `Site #${siteId}` : 'Site'),
            };
        } else {
            scope = {
                type: 'global',
                ref: 'global',
                label: rawScope.label || 'All Sites',
            };
        }
    }

    const capabilities = Array.isArray(raw?.capabilities)
        ? raw.capabilities.filter((item) => typeof item === 'string')
        : ['turn', 'model-input'];

    const principalId = String(raw?.principalId ?? raw?.principal_id ?? '').trim();

    const normalized = {
        appKey,
        scope,
        capabilities,
        principalId,
    };
    const agent = normalizeAgentHint(raw?.agent);
    if (agent) {
        normalized.agent = agent;
    }

    return normalized;
}

/**
 * Agent Workspace hint: which Agent card opened the chat. History metadata only;
 * the server validates it against the Workspace registry and never routes on it.
 */
export function normalizeAgentHint(raw) {
    if (!raw || typeof raw !== 'object') {
        return null;
    }
    const id = String(raw.id || '').trim();
    if (!/^[a-z][a-z0-9_]{2,63}$/.test(id)) {
        return null;
    }
    const taskId = String(raw.taskId || raw.task_id || '').trim();

    return taskId ? { id, taskId } : { id };
}

/**
 * Builds generic scope payload conforming to { type, ref, siteId, site_id }.
 */
export function buildScopePayload(scope) {
    if (!scope || scope.type === 'global') {
        return { type: 'global', ref: 'global' };
    }
    const siteId = scope.siteId ? Number(scope.siteId) : undefined;
    const ref = scope.ref || (siteId ? `site:${siteId}` : '');
    const payload = {
        type: 'site',
        ref,
    };
    if (siteId && siteId > 0) {
        payload.siteId = siteId;
        payload.site_id = siteId;
    }
    return payload;
}
