/**
 * §12 Website Strategy (Định hướng website) — 5 fixed strategic criteria, validation, and downstream contract.
 * Shared between Electron main (Agent prompt/validation) and renderer (overview chart + editor).
 */
export const WEBSITE_STRATEGY_CRITERIA = [
  { id: 'core', label: 'Chủ lực', description: 'Sản phẩm, dịch vụ và thế mạnh kinh doanh.', color: '#3b82f6' },
  { id: 'geo', label: 'GEO', description: 'Chuyên môn, giải đáp, khả năng được hệ thống AI tìm thấy và trích dẫn.', color: '#8b5cf6' },
  { id: 'traffic', label: 'Traffic', description: 'Mở rộng lượng truy cập tự nhiên.', color: '#10b981' },
  { id: 'engagement', label: 'Tương tác', description: 'Hướng dẫn, tư vấn, so sánh và nội dung hữu ích.', color: '#f59e0b' },
  { id: 'expansion', label: 'Mở rộng', description: 'Khoảng trống kiến thức, sản phẩm và cơ hội phát triển mới.', color: '#ec4899' },
];

const CRITERION_IDS = WEBSITE_STRATEGY_CRITERIA.map((c) => c.id);

function emptyCriteria() {
  return WEBSITE_STRATEGY_CRITERIA.map((c) => ({ id: c.id, direction: '', weight: '' }));
}

/**
 * Normalize server criteria array into canonical order. Returns null when legacy/unset (never fabricates weights).
 */
function normalizeCriteria(raw) {
  if (!Array.isArray(raw) || raw.length === 0) return null;
  const byId = new Map();
  for (const item of raw) {
    if (!item || typeof item !== 'object') continue;
    const id = String(item.id || '').trim();
    if (!CRITERION_IDS.includes(id) || byId.has(id)) continue;
    const direction = String(item.direction || '').trim();
    const w = item.weight;
    const weight = (w === '' || w === null || w === undefined) ? '' : (Number.isInteger(Number(w)) ? Number(w) : '');
    byId.set(id, { id, direction, weight });
  }
  if (byId.size !== CRITERION_IDS.length) return null;
  return CRITERION_IDS.map((id) => byId.get(id));
}

function criteriaWeightSum(criteria) {
  if (!Array.isArray(criteria)) return 0;
  return criteria.reduce((acc, c) => {
    const n = Number(c && c.weight);
    return acc + (c && c.weight !== '' && c.weight !== null && Number.isInteger(n) && n >= 0 ? n : 0);
  }, 0);
}

function isCriteriaComplete(criteria) {
  if (!Array.isArray(criteria) || criteria.length !== CRITERION_IDS.length) return false;
  const seen = new Set();
  let sum = 0;
  for (const c of criteria) {
    if (!c || !CRITERION_IDS.includes(c.id) || seen.has(c.id)) return false;
    seen.add(c.id);
    if (!String(c.direction || '').trim()) return false;
    if (c.weight === '' || c.weight === null || c.weight === undefined) return false;
    const w = Number(c.weight);
    if (!Number.isInteger(w) || w < 0 || w > 100) return false;
    sum += w;
  }
  return seen.size === CRITERION_IDS.length && sum === 100;
}

function sameCriteria(a, b) {
  if (!a && !b) return true;
  if (!a || !b) return false;
  return JSON.stringify(a) === JSON.stringify(b);
}

/** Server rows → UI rows: numeric site ids, primary domain (seo_is_main) first, server order otherwise. */
export function directionRows(sites) {
  const rows = (Array.isArray(sites) ? sites : []).map((s, i) => {
    const draftCriteria = normalizeCriteria(s.criteria_draft);
    const confirmedCriteria = normalizeCriteria(s.criteria);
    const criteria = draftCriteria || confirmedCriteria || emptyCriteria();
    const hasCriteria = !!(draftCriteria || confirmedCriteria);
    const dirConfirmed = !!s.direction_confirmed_at && (!s.direction_draft || s.direction_draft === s.direction);
    const critConfirmed = hasCriteria ? (!!confirmedCriteria && (!draftCriteria || sameCriteria(draftCriteria, confirmedCriteria))) : true;
    return {
      site_id: Number(s.site_id),
      domain: s.domain || `Website #${s.site_id}`,
      is_primary_domain: s.is_primary_domain === true,
      direction: String(s.direction_draft || s.direction || ''),
      // Text in effect (confirmed), kept apart from the proposal being edited.
      confirmed_direction: s.direction_confirmed_at ? String(s.direction || '') : '',
      confirmed_at: s.direction_confirmed_at || null,
      criteria,
      has_criteria: hasCriteria,
      confirmed: dirConfirmed && critConfirmed && isCriteriaComplete(criteria),
      // Version in effect + impact review against the current approved research (never an invalidation).
      lifecycle: s.direction_lifecycle || null,
      period_priorities: Array.isArray(s.period_priorities) ? s.period_priorities : ((s.direction_lifecycle && s.direction_lifecycle.active && s.direction_lifecycle.active.period_priorities) || []),
      depends_on_gaps: Array.isArray(s.depends_on_gaps) ? s.depends_on_gaps : ((s.direction_lifecycle && s.direction_lifecycle.active && s.direction_lifecycle.active.depends_on_gaps) || []),
      order: i,
    };
  });
  return rows.sort((a, b) => (Number(b.is_primary_domain) - Number(a.is_primary_domain)) || (a.order - b.order));
}

export function rowWeightSum(row) {
  return criteriaWeightSum(row && row.criteria);
}

export function isRowValid(row) {
  return !!(row && String(row.direction || '').trim() && isCriteriaComplete(row.criteria));
}
