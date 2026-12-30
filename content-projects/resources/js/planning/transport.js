/** Requests of Planning on the Web: panel session + CSRF, same actions and answers as the Native Manager API. */
export function createTransport({ api, csrf }) {
  let domains = new Map();
  /** Server messages name a website by its number; the Manager knows it by its domain. */
  const readable = (text) => String(text).replace(/^[A-Z][A-Z0-9_]{4,}:\s*/, '').replace(/\b[Ww]ebsite (\d+)\b/g, (m, id) => domains.get(Number(id)) || m);
  const call = async (method, path, params = {}) => {
    const clean = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== undefined && v !== null && v !== ''));
    const query = method === 'GET' && Object.keys(clean).length ? '?' + new URLSearchParams(clean) : '';
    let res;
    try {
      res = await fetch(api + '/' + path + query, {
        method, credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(method === 'POST' ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf } : {}) },
        ...(method === 'POST' ? { body: JSON.stringify(params) } : {}),
      });
    } catch {
      throw Object.assign(new Error('Mất kết nối tới máy chủ. Thao tác có thể đã được ghi nhận: tải lại trước khi làm lại.'), { code: 'offline' });
    }
    const body = await res.json().catch(() => null);
    if (res.ok && body !== null) return body;
    const code = (body && body.error && body.error.code) || (res.status === 419 ? 'session_expired' : 'http_' + res.status);
    const message = res.status === 419 || res.status === 401 ? 'Phiên đăng nhập đã hết hạn. Tải lại trang để tiếp tục.'
      : (body && body.error && body.error.message) || 'Máy chủ trả lỗi ' + res.status + '.';
    throw Object.assign(new Error(readable(message)), { code, status: res.status, prepare: body && body.prepare });
  };
  const get = (path, params) => call('GET', path, params);
  const post = (path, params) => call('POST', path, params);
  const P = 'planning/';
  return {
    get, post,
    nameSites: (sites) => { domains = new Map((sites || []).map((x) => [Number(x.id), x.domain])); },
    bootstrap: () => get(P + 'bootstrap'),
    overview: (month) => get(P + 'overview', { month }),
    settings: () => get(P + 'settings'),
    saveSettings: (body) => post(P + 'settings-save', body),
    schedule: (month) => get(P + 'schedule', { month }),
    prepareReadiness: () => get(P + 'prepare-readiness'),
    sessionStart: (body) => post(P + 'session-start', body),
    sessionBoard: (ref) => get(P + 'session-board', { session_ref: ref }),
    sessionAdvance: (ref) => post(P + 'session-advance', { session_ref: ref }),
    sessionRetry: (ref) => post(P + 'session-retry', { session_ref: ref }),
    sessionAdjust: (ref, body) => post(P + 'session-adjust', { ...body, session_ref: ref }),
    sessionReanalyze: (ref) => post(P + 'session-reanalyze', { session_ref: ref, confirm: true }),
    sessionApprovePlan: (ref) => post(P + 'session-approve-plan', { session_ref: ref }),
    sessionCancel: (ref) => post(P + 'session-cancel', { session_ref: ref }),
    sessionWorkPlan: (ref, month) => get(P + 'session-work-plan', { session_ref: ref, month }),
    sessionWorkPlanDecide: (ref, month, decisions) => post(P + 'session-work-plan-decide', { session_ref: ref, month, decisions }),
    sessionHandoffPreview: (ref, selection) => post(P + 'session-handoff-preview', { ...selection, session_ref: ref }),
    sessionHandoff: (ref, selection, hash) => post(P + 'session-handoff', { ...selection, session_ref: ref, batch_hash: hash }),
    exportUrl: (ref) => api + '/' + P + 'session-export?' + new URLSearchParams({ session_ref: ref }),
    historySessions: () => get(P + 'history-sessions'),
    compare: (left, right) => get(P + 'history-compare', { left_ref: left, right_ref: right }),
    planShow: (ref) => get(P + 'plan-show', { plan_ref: ref }),
    approveBulk: (ref, items, site) => post(P + 'plan-approve-bulk', { plan_ref: ref, item_refs: items, site_id: site }),
    saveProposal: (ref, item, proposal, site) => post(P + 'plan-save-proposal', { plan_ref: ref, item_ref: item, proposal, site_id: site }),
    itemEdit: (ref, item, fields, site) => post('content-plans/edit', { plan_ref: ref, ref: item, fields, site_id: site }),
    itemsExclude: (ref, refs, excluded, site) => post('content-plans/' + (excluded ? 'exclude' : 'include'), { plan_ref: ref, refs, site_id: site }),
    industrySummary: (key) => get('industry/summary', { key }),
    directionSave: (key, items) => post('industry/direction-draft-save', { key, items }),
    directionConfirm: (key, items) => post('industry/direction-confirm', { key, items }),
    directionKeep: (key, ids) => post('industry/direction-keep', { key, site_ids: ids }),
    foundationStatus: (site) => get('foundation/status', { site_id: site }),
    strategy: (site) => get('foundation/strategy', { site_id: site }),
    orientationConfirm: (site, directions) => post('foundation/orientation-confirm', { site_id: site, ...(directions ? { directions } : {}) }),
    orientationDismiss: (site, note) => post('foundation/orientation-dismiss-additions', { site_id: site, note }),
    research: (action, params) => get('market-research/' + action, params),
    researchAct: (action, body) => post('market-research/' + action, body),
    linkTargets: (ref, site, item) => get('link-pool/targets', { plan_ref: ref, site_id: site, refs: item, per_item: 8 }),
    setLinks: (ref, site, item, links) => post('link-pool/set-links', { plan_ref: ref, site_id: site, ref: item, links }),
  };
}
