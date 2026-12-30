import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { createTransport } from './transport';
import { childRefs } from './plan-flow.mjs';
import { StatusLine, errText, monthLabel, useAction } from './shared';
import { PlanTab } from './PlanTab';
import { ItemsTab } from './ItemsTab';
import { HandoffTab } from './HandoffTab';
import { CapacityTab } from './CapacityTab';
import { PrepareTab } from './PrepareTab';
import { ResearchTab } from './ResearchTab';
import { HistoryTab } from './HistoryTab';

const TABS = [['plan', 'Tổng quan'], ['items', 'Bài và Idea'], ['handoff', 'Phân công và giao bài'], ['capacity', 'Năng lực'], ['prepare', 'Chuẩn bị'], ['research', 'Nghiên cứu thị trường'], ['history', 'Lịch sử']];
/** Section names used inside the screens → the tab that holds them. */
const SECTION_TAB = { websites: 'items', 'work-plan': 'handoff', handoff: 'handoff', allocation: 'plan', assessment: 'plan' };
const WITH_WORK_PLAN = ['review', 'deploying', 'completed'];

const PLAN_STATE = { analyzing: 'đang phân tích', review: 'chờ duyệt', deploying: 'đang giao bài' };
const planLabel = (s) => monthLabel(s.period_start) + (s.period_end !== s.period_start ? ' – ' + monthLabel(s.period_end) : '') + ' · ' + (PLAN_STATE[s.phase] || s.phase);

const query = () => new URLSearchParams(window.location.search);
/** Tab and opened plan stay in the address, so a reload or a shared link shows the same screen. */
function remember(values) {
  const q = query();
  for (const [k, v] of Object.entries(values)) { if (v) q.set(k, v); else q.delete(k); }
  window.history.replaceState(window.history.state, '', window.location.pathname + (q.toString() ? '?' + q : ''));
}

function monthsOf(session) {
  const out = [];
  let m = session && session.period_start;
  while (m && m <= session.period_end && out.length < 12) {
    out.push(m);
    const [y, n] = m.split('-').map(Number);
    m = n === 12 ? y + 1 + '-01' : y + '-' + String(n + 1).padStart(2, '0');
  }
  return out;
}

/** Everything the tabs read about one plan. Loaded together, so no tab shows an older state than another. */
export function PlanningApp({ urls, csrf }) {
  const transport = useMemo(() => createTransport({ api: urls.api, csrf }), [urls.api, csrf]);
  const [tab, setTabState] = useState(() => (TABS.some(([k]) => k === query().get('tab')) ? query().get('tab') : 'plan'));
  const [openRef, setOpenRef] = useState(() => query().get('plan') || '');
  const [sites, setSites] = useState(null);
  const [board, setBoard] = useState(null);
  const [plans, setPlans] = useState(null);
  const [workPlan, setWorkPlan] = useState(null);
  const [workError, setWorkError] = useState('');
  const [month, setMonth] = useState('');
  const [siteId, setSiteId] = useState(0);
  const [loadError, setLoadError] = useState('');
  const [picked, setPicked] = useState([]); // articles chosen in "Bài và Idea" for the hand-over
  const action = useAction();

  const setTab = useCallback((t) => { setTabState(t); remember({ tab: t === 'plan' ? '' : t }); action.setNotice(''); action.setError(null); }, []);
  const open = useCallback((ref) => { setOpenRef(ref || ''); remember({ plan: ref || '' }); setBoard(null); setPlans(null); setWorkPlan(null); setMonth(''); setPicked([]); }, []);

  useEffect(() => { transport.bootstrap().then((b) => { transport.nameSites(b.sites); setSites(b.sites); }, (e) => setLoadError(errText(e))); }, [transport]);
  useEffect(() => {
    const go = (e) => setTab(SECTION_TAB[e.detail] || 'plan');
    window.addEventListener('ops-planning:go', go);
    return () => window.removeEventListener('ops-planning:go', go);
  }, [setTab]);

  /** Shown only once its articles and staff draft are read: a new plan never appears with counts of 0. */
  const applyBoard = useCallback(async (b) => {
    const ref = b && b.session && b.session.session_ref;
    const withWork = ref && WITH_WORK_PLAN.includes(b.phase);
    const [p, w] = await Promise.allSettled([Promise.all(ref ? childRefs(b).map((r) => transport.planShow(r)) : []), withWork ? transport.sessionWorkPlan(ref, month || undefined) : Promise.resolve(null)]);
    setBoard(b);
    if (p.status === 'fulfilled') setPlans(p.value); else setLoadError(errText(p.reason));
    setWorkPlan(w.status === 'fulfilled' ? w.value : null);
    setWorkError(w.status === 'fulfilled' ? '' : errText(w.reason));
    return b;
  }, [transport, month]);

  const load = useCallback(async () => {
    setLoadError('');
    try {
      return await applyBoard(await transport.sessionBoard(openRef || undefined));
    } catch (e) {
      setLoadError(errText(e));
      return null;
    }
  }, [transport, openRef, applyBoard]);
  useEffect(() => { load(); }, [load]);

  const session = board && board.session;
  const months = monthsOf(session);
  const eligibility = session && session.eligibility;
  const ineligible = !!(eligibility && eligibility.eligible === false);
  const prepareBlocked = !!(board && board.prepare && board.prepare.ready === false);
  const phase = board && board.phase;
  // Why nothing can be changed, in the words shown to the Manager. Empty: the plan is open.
  const readOnly = !session ? '' : ineligible ? 'Kế hoạch này chỉ để xem: được tạo khi bước Chuẩn bị chưa hoàn tất.'
    : phase === 'completed' ? 'Kế hoạch đã kết thúc kỳ, chỉ xem.' : phase === 'cancelled' ? 'Kế hoạch đã hủy, chỉ xem.' : phase === 'superseded' ? 'Kế hoạch đã được thay thế, chỉ xem.' : '';
  const locked = !readOnly && prepareBlocked ? 'Bước Chuẩn bị chưa hoàn tất ở mọi website nên chưa tạo, duyệt hay giao được.' : '';
  const ctx = { transport, urls, sites: sites || [], board, setBoard, applyBoard, plans, workPlan, setWorkPlan, workError, siteId, month: (workPlan && workPlan.month) || month || months[0] || '', readOnly, locked, ineligible, prepareBlocked, reload: load, open, openRef, setTab, picked, setPicked, ...action };
  const ready = sites && board;

  return (
    <div className="stack" data-app="planning" data-phase={phase || ''}>
      <div className="cp-head">
        <div>
          <div className="muted" data-field="session-title">{session ? session.title + ' · phiên bản ' + session.revision : 'Từ nghiên cứu và chuẩn bị website đến giao bài cho nhân viên.'}</div>
        </div>
        <div className="cp-scope">
          {(board && board.open_sessions || []).length > 1 && (
            <label>Kế hoạch
              <select value={(session && session.session_ref) || ''} data-field="open-plan" onChange={(e) => open(e.target.value)}>
                {session && !board.open_sessions.some((s) => s.session_ref === session.session_ref) && <option value={session.session_ref}>{session.title}</option>}
                {board.open_sessions.map((s) => <option key={s.session_ref} value={s.session_ref}>{planLabel(s)}</option>)}
              </select>
            </label>
          )}
          {months.length > 0 && (
            <label>Tháng
              <select value={ctx.month} data-field="month" onChange={(e) => { setPicked([]); setMonth(e.target.value); }}>{months.map((m) => <option key={m} value={m}>{monthLabel(m)}</option>)}</select>
            </label>
          )}
          <label>Website
            <select value={siteId} data-field="site" onChange={(e) => setSiteId(Number(e.target.value))}>
              <option value={0}>Tất cả website</option>
              {(sites || []).map((s) => <option key={s.id} value={s.id}>{s.domain}</option>)}
            </select>
          </label>
          <button data-act="reload" disabled={!!action.busy} onClick={() => action.run('reload', load)}>Tải lại</button>
        </div>
      </div>
      {openRef && session && !(board.open_sessions || []).some((s) => s.session_ref === session.session_ref) && (
        <div className="banner row between" data-state="opened-plan"><span>Đang xem {session.title} từ Lịch sử.</span><button className="link" onClick={() => open('')}>Về kế hoạch hiện tại</button></div>
      )}
      <div className="tabs" role="tablist" style={{ marginBottom: 0 }}>
        {TABS.map(([k, label]) => <button key={k} role="tab" aria-selected={tab === k} className={tab === k ? 'on' : ''} data-tab={k} onClick={() => setTab(k)}>{label}</button>)}
      </div>
      {loadError && <div className="banner danger row between" data-state="error"><span>{loadError}</span><button onClick={load}>Thử lại</button></div>}
      <StatusLine error={action.error} notice={action.notice} busy={action.busy} />
      {!ready ? !loadError && <div className="card muted" data-state="loading">Đang tải…</div> : (
        <>
          {tab === 'plan' && <PlanTab {...ctx} />}
          {tab === 'items' && <ItemsTab {...ctx} />}
          {tab === 'handoff' && <HandoffTab {...ctx} />}
          {tab === 'capacity' && <CapacityTab {...ctx} />}
          {tab === 'prepare' && <PrepareTab {...ctx} />}
          {tab === 'research' && <ResearchTab {...ctx} />}
          {tab === 'history' && <HistoryTab transport={transport} sites={sites} onOpenSession={(ref) => { open(ref); setTab('plan'); }} />}
        </>
      )}
    </div>
  );
}
