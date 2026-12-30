import React, { useEffect, useMemo, useState } from 'react';
import { PlanDashboard } from './MasterDashboard';
import { StandaloneCompare } from './StandaloneCompare';
import { countStages, itemsOf } from './plan-flow.mjs';
import { capacityNow } from './master-dashboard.mjs';
import { Bar, ExportButton, StepPill, dayLabel, errText, fmtTime, monthLabel, num, shiftMonth, siteLabel } from './shared';

const ADVANCE_MS = 3500;
const NATIVE_MS = 15000;
const PHASE = { analyzing: ['Đang phân tích', 'pill-partial'], review: ['Chờ duyệt', 'pill-partial'], deploying: ['Đang triển khai', 'pill-ok'], completed: ['Đã kết thúc kỳ', ''], cancelled: ['Đã hủy', ''], superseded: ['Đã thay thế', ''] };

/** Tổng quan: where the month stands, then the one step the plan is waiting for. The server owns every state. */
export function PlanTab(ctx) {
  const { board, prepareBlocked, readOnly, setTab, transport, sites, open } = ctx;
  const phase = board.phase;
  const [mode, setMode] = useState(''); // '', 'replace' this plan, or 'next': a plan for a month ahead
  return (
    <div className="stack" data-panel="plan" data-phase={phase}>
      <Facts {...ctx} />
      {readOnly && <div className="banner warn" data-state="read-only">{readOnly}</div>}
      {prepareBlocked && <PrepareGate prepare={board.prepare} onOpen={() => setTab('prepare')} />}
      {(phase === 'none' || mode) && !prepareBlocked && <Create key={mode} {...ctx} replacing={mode === 'replace'} onClose={() => setMode('')} />}
      {phase === 'none' && (board.trial_sessions || []).length > 0 && (
        <details className="card"><summary>Phiên thử nghiệm đã lưu ({board.trial_sessions.length})</summary>
          <ul className="small">{board.trial_sessions.map((t) => <li key={t.session_ref}>{t.title} · {dayLabel(t.created_at)} <button className="link" onClick={() => open(t.session_ref)}>Mở</button></li>)}</ul>
        </details>
      )}
      {phase === 'analyzing' && <Analyzing key={board.session.session_ref} {...ctx} />}
      {phase === 'review' && <Review key={board.session.session_ref + ':' + board.session.revision} {...ctx} />}
      {['deploying', 'completed'].includes(phase) && <Progress {...ctx} onReplace={() => setMode('replace')} onNext={() => setMode('next')} replacing={!!mode} />}
      {phase !== 'analyzing' && <StandaloneCompare data={board.standalone} sites={sites} />}
      {board.session && phase !== 'review' && <div><ExportButton transport={transport} sessionRef={board.session.session_ref} /></div>}
    </div>
  );
}

/** The numbers a Manager asks for first, the same in every phase. */
function Facts({ board, plans }) {
  const p = board.prepare || {};
  const s = board.summary || {};
  const cap = board.capacity || {};
  const c = plans && plans.length ? countStages(itemsOf(plans)) : null;
  const assigned = board.progress ? board.progress.assigned : c ? c.handed : null;
  const products = plans && plans.length ? itemsOf(plans).filter((i) => i.content_type === 'product' && !['excluded', 'quarantined'].includes(i.stage)).length : null;
  const [label, cls] = PHASE[board.phase] || ['Chưa có kế hoạch', ''];
  const free = capacityNow(board);
  const left = board.session ? free.value : cap.remaining == null ? null : Math.max(0, cap.remaining - Number(cap.reserved_for_sessions || 0));
  return (
    <section className="card" data-section="facts">
      <div className="pl-facts">
        <div data-fact="prepare"><span className="muted small">Chuẩn bị</span><b>{num(p.ready_site_count)} / {num(p.site_count)}</b><span className="muted small">website sẵn sàng</span></div>
        <div data-fact="plan"><span className="muted small">Kế hoạch hiện tại</span><b><span className={'pill ' + cls}>{label}</span></b>{board.session && <span className="muted small">{monthLabel(board.session.period_start)}{board.session.period_end !== board.session.period_start ? ' – ' + monthLabel(board.session.period_end) : ''}</span>}</div>
        <div data-fact="target"><span className="muted small">Mục tiêu</span><b>{num(s.target)}</b>{board.session && <span className="muted small">{num(s.new)} viết mới · {num(s.rewrite)} viết lại</span>}</div>
        {products != null && <div data-fact="products"><span className="muted small">Bài viết / Sản phẩm</span><b>{num(c.active - products)} / {num(products)}</b></div>}
        <div data-fact="assigned"><span className="muted small">Đã giao</span><b>{num(assigned)}</b>{board.session && assigned != null && s.target != null && <span className="muted small">còn {num(Math.max(0, s.target - assigned))} chưa giao</span>}</div>
        <div data-fact="ideas"><span className="muted small">Idea đã duyệt</span><b>{c ? num(c.approved + c.handed) + ' / ' + num(c.active) : '—'}</b>{c && c.review > 0 && <span className="muted small">{num(c.review)} chờ duyệt</span>}</div>
        <div data-fact="capacity"><span className="muted small">Năng lực còn trống</span><b>{num(left)}</b><span className="muted small">{cap.usage_available === false ? cap.usage_error : num(cap.writers) + ' nhân viên · đã dùng ' + num(cap.used) + '/' + num(cap.total) + (Number(cap.reserved_for_sessions) > 0 ? ', giữ cho kế hoạch ' + num(cap.reserved_for_sessions) : '') + ' tháng ' + monthLabel(cap.month)}</span></div>
      </div>
    </section>
  );
}

function PrepareGate({ prepare, onOpen }) {
  return (
    <section className="card stack tight" data-state="prepare-required">
      <div className="row between"><h3>{prepare.title || 'Chưa sẵn sàng lập kế hoạch'}</h3><button className="primary" onClick={onOpen}>Xem bước Chuẩn bị</button></div>
      <div>{prepare.message}</div>
      {(prepare.affected_domains || []).length > 0 && <div className="muted small">Website còn thiếu: {prepare.affected_domains.join(', ')}</div>}
    </section>
  );
}

function Create({ transport, board, applyBoard, open, busy, run, setTab, replacing, onClose }) {
  const [duration, setDuration] = useState((board.defaults && board.defaults.duration_months) || 1);
  const percent = (board.defaults && board.defaults.new_percent) ?? null;
  const now = (board.today || '').slice(0, 7);
  const months = Array.from({ length: (board.months_ahead || 0) + 1 }, (_, i) => shiftMonth(now, i));
  const openPlans = (board.open_sessions || []).filter((s) => s.phase === 'deploying');
  // Replacing keeps the month of the plan; a new plan starts at the first month no open plan covers.
  const [month, setMonth] = useState(() => (replacing && board.session && months.includes(board.session.period_start) ? board.session.period_start
    : (!replacing && months.find((m) => !openPlans.some((s) => s.period_start <= m && s.period_end >= m))) || now));
  const [cap, setCap] = useState(null);
  const [capError, setCapError] = useState('');
  useEffect(() => {
    let stop = false;
    setCap(null); setCapError('');
    transport.schedule(month).then((d) => { if (!stop) setCap(d); }, (e) => { if (!stop) setCapError(errText(e)); });
    return () => { stop = true; };
  }, [transport, month]);
  const end = shiftMonth(month, duration - 1);
  const replaced = openPlans.filter((s) => s.period_start <= end && s.period_end >= month);
  const known = !!cap && cap.usage_available !== false && cap.remaining != null;
  // Approving the new plan releases what the approved plans of this period still hold, so the server plans with that part too.
  const expected = known ? Math.max(0, cap.remaining) + (duration - 1) * Number(cap.capacity || 0) : null;
  const why = capError || (!cap ? 'Đang đọc năng lực của tháng…' : !known ? cap.usage_error || 'Chưa xác định được năng lực nhân sự.' : board.site_count === 0 ? 'Chưa có website.' : '');
  return (
    <section className="card stack" data-state="create">
      <h3>{replacing ? 'Lập kế hoạch thay thế' : 'Tạo kế hoạch'}</h3>
      {replaced.length > 0 && <div className="banner warn" data-state="replaces">{replaced.map((s) => s.title).join(', ')} vẫn chạy cho đến khi kế hoạch mới được duyệt, sau đó được thay thế. Bài đã giao không bị ảnh hưởng. Idea chưa giao không tự chuyển sang kế hoạch mới.</div>}
      <div className="pl-facts">
        <label><span className="muted small">Bắt đầu từ tháng</span>
          <select value={month} data-field="start-month" onChange={(e) => setMonth(e.target.value)}>{months.map((m) => <option key={m} value={m}>{monthLabel(m)}{m === now ? ' (tháng này)' : ''}</option>)}</select>
        </label>
        <div><span className="muted small">Phạm vi</span><b>{num(board.site_count)} website</b><span className="muted small">Chọn website và tỷ trọng sau khi phân tích</span></div>
        <div><span className="muted small">Viết mới / Viết lại</span><b>{percent == null ? '—' : percent + '% / ' + (100 - percent) + '%'}</b><button className="link small" style={{ textAlign: 'left', padding: 0 }} onClick={() => setTab('capacity')}>Đổi trong Năng lực</button></div>
        <div data-field="expected"><span className="muted small">Dự kiến theo năng lực</span><b>{expected == null ? '—' : num(expected) + ' bài'}</b>{known && <span className="muted small">Tháng {monthLabel(month)}: đã giao {num(cap.assigned)}/{num(cap.capacity)}</span>}{duration > 1 && <span className="muted small">Các tháng sau là dự kiến</span>}</div>
      </div>
      <div className="row">
        <span>Thời hạn</span>
        <div className="si-toggle" role="group" aria-label="Thời hạn">{(board.durations || [1, 3, 6, 12]).map((d) => <button key={d} className={duration === d ? 'on' : ''} aria-pressed={duration === d} data-duration={d} onClick={() => setDuration(d)}>{d} tháng</button>)}</div>
      </div>
      <div className="row">
        <button className="primary" data-act="session-start" disabled={!!busy || !!why} title={why} onClick={() => run('start', async () => {
          const b = await transport.sessionStart({ start_month: month, duration_months: duration, new_percent: percent });
          open('');
          onClose();
          return applyBoard(b);
        }, (b) => (b.reused ? 'Đang có kế hoạch chưa duyệt, đã mở lại kế hoạch đó.' : 'Đã tạo kế hoạch. Máy chủ đang chuẩn bị dữ liệu.'))}>Tạo kế hoạch</button>
        {board.phase !== 'none' && <button className="link" onClick={onClose}>Bỏ qua</button>}
        {why && <span className="muted small">{why}</span>}
      </div>
      <div className="muted small">Máy chủ chuẩn bị dữ liệu, sau đó Agent trong Native Desktop phân tích và đề xuất phân bổ. Duyệt, điều chỉnh và giao bài làm được ngay trên Web.</div>
    </section>
  );
}

function CancelPlan({ transport, board, applyBoard, busy, run }) {
  const [ask, setAsk] = useState(false);
  if (!ask) return <button className="danger-ghost" data-act="session-cancel" disabled={!!busy} onClick={() => setAsk(true)}>Hủy kế hoạch</button>;
  return (
    <span className="row banner warn" data-state="cancel-confirm">
      <span>Hủy kế hoạch này? Kế hoạch đã hủy chỉ xem lại được trong Lịch sử.</span>
      <button className="danger" data-act="session-cancel-confirm" disabled={!!busy} onClick={() => run('cancel', async () => { await transport.sessionCancel(board.session.session_ref); return applyBoard(await transport.sessionBoard()); }, 'Đã hủy kế hoạch.')}>Hủy kế hoạch</button>
      <button className="link" onClick={() => setAsk(false)}>Giữ lại</button>
    </span>
  );
}

/** The server runs its own steps while this page asks; the Agent step waits for Native and never looks finished here. */
function Analyzing(ctx) {
  const { transport, board, setBoard, applyBoard, busy, run, prepareBlocked } = ctx;
  const ref = board.session.session_ref;
  const wf = board.workflow || {};
  const [pollError, setPollError] = useState('');
  const [tries, setTries] = useState(0);
  const idle = prepareBlocked || wf.failed || wf.blocked;
  useEffect(() => {
    if (idle) return undefined;
    let stop = false;
    const timer = setTimeout(async () => {
      try {
        const next = wf.needs_agent ? await transport.sessionBoard(ref) : await transport.sessionAdvance(ref);
        if (stop) return;
        setPollError('');
        if (next.phase === 'analyzing') setBoard(next);
        else { ctx.setNotice(next.phase === 'review' ? 'Agent đã phân tích xong. Xem kết quả rồi duyệt kế hoạch.' : ''); await applyBoard(next); }
      } catch (e) {
        if (!stop) { setPollError(e.message); setTries((n) => n + 1); }
      }
    }, wf.needs_agent ? NATIVE_MS : ADVANCE_MS);
    return () => { stop = true; clearTimeout(timer); };
  }, [transport, ref, board, idle, tries]);
  const steps = wf.steps || [];
  const done = steps.filter((s) => ['done', 'attention'].includes(s.status)).length;
  return (
    <section className="card stack" data-state="analyzing">
      <div className="row between"><h3>Tiến độ phân tích {done}/{steps.length}</h3><CancelPlan {...ctx} /></div>
      <Bar value={done} total={steps.length} />
      {wf.needs_agent && !idle && <div className="banner info" data-state="waiting-native"><b>Đang chờ Native.</b> Mở SEO-OPS Desktop, vào Planning để Agent phân tích kế hoạch này. Trang này tự cập nhật khi có kết quả.</div>}
      {wf.failed && (
        <div className="banner danger row between"><span>Một bước bị lỗi. Kết quả các bước trước được giữ nguyên.</span>
          <button disabled={!!busy} data-act="step-retry" onClick={() => run('retry', async () => applyBoard(await transport.sessionRetry(ref)), 'Đang chạy lại từ bước lỗi.')}>Chạy lại từ bước lỗi</button></div>
      )}
      {pollError && <div className="banner warn">Chưa đọc được tiến độ: {pollError} Trang sẽ tự thử lại.</div>}
      <ol className="pl-steps">
        {steps.map((s, i) => (
          <li key={s.key} className={'pl-step pl-step-' + s.status} data-step={s.key}>
            <div className="row between"><span><b>{i + 1}.</b> {s.label}</span>{s.agent && s.status === 'waiting' ? <span className="pill pill-partial">Chờ Native</span> : <StepPill status={s.status} />}</div>
            {s.message && <div className="muted small">{s.message}{s.updated_at ? ' · ' + fmtTime(s.updated_at) : ''}</div>}
          </li>
        ))}
      </ol>
    </section>
  );
}

const productCount = (plans, siteId, kind) => itemsOf(plans, siteId).filter((i) => i.kind === kind && i.content_type === 'product' && !['excluded', 'quarantined'].includes(i.stage)).length;

function Review(ctx) {
  const { transport, board, applyBoard, sites, plans, workPlan, busy, run, locked, readOnly, ineligible, setTab } = ctx;
  const ref = board.session.session_ref;
  const rows = board.allocation_rows || [];
  const start = () => ({ weights: Object.fromEntries(rows.map((r) => [r.site_id, r.weight ?? 0])), products: { new: {}, rewrite: {} }, reason: '' });
  const [draft, setDraft] = useState(null);
  const [confirmRe, setConfirmRe] = useState(false);
  const [gsc, setGsc] = useState(null);
  useEffect(() => { let on = true; transport.overview(board.session.period_start).then((o) => on && setGsc(o.gsc || {}), () => on && setGsc({})); return () => { on = false; }; }, [transport, ref]);
  const sum = useMemo(() => (draft ? Object.values(draft.weights).reduce((a, b) => a + Number(b || 0), 0) : 0), [draft]);
  const badSum = Math.abs(sum - 100) > 0.05;
  const written = plans ? itemsOf(plans).filter((i) => ['review', 'approved'].includes(i.stage)).length : 0;
  const drop = written > 0 ? num(written) + ' Idea của phiên bản này sẽ không chuyển sang phiên bản mới.' : '';
  const off = !!busy || !!locked || !!readOnly;
  const setProduct = (kind, id, value) => setDraft((d) => ({ ...d, products: { ...d.products, [kind]: { ...d.products[kind], [id]: value } } }));
  const save = () => run('adjust', async () => {
    const products = Object.fromEntries(['new', 'rewrite'].map((k) => [k, Object.fromEntries(Object.entries(draft.products[k]).filter(([, v]) => v !== '').map(([id, v]) => [id, Number(v)]))]));
    const typed = Object.values(products).some((m) => Object.keys(m).length);
    const reason = draft.reason.trim() || 'Manager điều chỉnh phân bổ';
    return applyBoard(await transport.sessionAdjust(ref, { weights: draft.weights, reason, ...(typed ? { products, mix_reason: reason } : {}) }));
  }, 'Đã lưu phiên bản mới. Danh sách bài đã được chọn lại theo phân bổ này.');

  return (
    <div className="stack" data-state="review">
      <PlanDashboard board={board} sites={sites} gsc={gsc} plans={plans} workPlan={workPlan} ineligible={ineligible}
        exportButton={<ExportButton transport={transport} sessionRef={ref} />}
        weights={draft && draft.weights} setWeight={(id, v) => setDraft((d) => ({ ...d, weights: { ...d.weights, [id]: v } }))}
        adjustButton={!draft && <button data-act="adjust" disabled={off} title={readOnly || locked} onClick={() => setDraft(start())}>Điều chỉnh phân bổ</button>}
        editBar={draft && (
          <div className="stack" data-form="adjust">
            <div className="muted small">Đặt tỷ trọng 0 để không lập kế hoạch cho website đó. Số sản phẩm để trống thì giữ cơ cấu hiện tại.</div>
            <div className="table-wrap"><table className="dt">
              <thead><tr><th>Số sản phẩm theo website</th><th className="num">Trong bài viết mới</th><th className="num">Trong bài viết lại</th></tr></thead>
              <tbody>{rows.map((r) => (
                <tr key={r.site_id}><td>{siteLabel(sites, r.site_id)}</td>{['new', 'rewrite'].map((k) => (
                  <td key={k} className="num"><input className="cp-num" type="number" min="0" aria-label={'Số sản phẩm ' + (k === 'new' ? 'viết mới ' : 'viết lại ') + siteLabel(sites, r.site_id)} data-field={'products-' + k} placeholder={plans ? String(productCount(plans, r.site_id, k)) : ''} value={draft.products[k][r.site_id] ?? ''} onChange={(e) => setProduct(k, r.site_id, e.target.value)} /></td>))}</tr>
              ))}</tbody>
            </table></div>
            <label className="field">Lý do điều chỉnh<input value={draft.reason} data-field="reason" onChange={(e) => setDraft({ ...draft, reason: e.target.value })} /></label>
            {drop && <div className="banner warn" data-field="drop-ideas">{drop}</div>}
            <div className="row">
              <button className="primary" data-act="adjust-save" disabled={off || badSum} onClick={save}>Lưu phân bổ</button>
              <button className="link" onClick={() => setDraft(null)}>Bỏ qua</button>
              <span className={badSum ? 'danger-text' : 'muted small'} data-field="weight-sum">Tổng tỷ trọng {Math.round(sum * 100) / 100}%{badSum ? ', cần đúng 100%' : ''}</span>
            </div>
          </div>
        )} />
      <section className="card stack" data-section="approve">
        <h3>Duyệt kế hoạch</h3>
        <div className="muted">Duyệt để chốt mục tiêu và phân bổ. Chưa có bài nào được giao ở bước này.</div>
        <div className="row">
          <button className="primary" data-act="session-approve-plan" disabled={off || !!draft} title={readOnly || locked || (draft ? 'Lưu hoặc bỏ điều chỉnh trước' : '')} onClick={() => run('approve', async () => applyBoard(await transport.sessionApprovePlan(ref)), 'Đã duyệt kế hoạch. Tiếp theo: duyệt Idea, rồi giao bài.')}>Duyệt kế hoạch</button>
          <button onClick={() => setTab('items')}>Xem từng bài</button>
          {!confirmRe ? <button data-act="reanalyze" disabled={off || !!draft} onClick={() => setConfirmRe(true)}>Phân tích lại</button> : (
            <span className="row banner warn"><span>Agent trong Native sẽ phân tích lại và tạo phiên bản mới. {drop}</span>
              <button data-act="reanalyze-confirm" disabled={off} onClick={() => run('reanalyze', async () => applyBoard(await transport.sessionReanalyze(ref)), 'Đã yêu cầu phân tích lại. Mở Native để Agent chạy.')}>Phân tích lại</button>
              <button className="link" onClick={() => setConfirmRe(false)}>Bỏ qua</button></span>
          )}
          {!readOnly && <CancelPlan {...ctx} />}
        </div>
      </section>
    </div>
  );
}

const KIND = { new: 'Viết mới', rewrite: 'Viết lại' };

function Progress({ board, sites, siteId, urls, setTab, readOnly, locked, onReplace, onNext, replacing }) {
  const p = board.progress || {};
  const only = (r) => !siteId || Number(r.site_id) === Number(siteId);
  const projects = p.projects || [];
  const dropped = (p.dropped || []).filter(only);
  return (
    <div className="stack" data-state="deploying">
      <section className="card stack">
        <div className="row between">
          <h3>Tiến độ</h3>
          <span className="row">
            {!readOnly && p.remaining > 0 && <button className="primary" data-act="go-handoff" disabled={!!locked} title={locked} onClick={() => setTab('handoff')}>Giao bài</button>}
            {!replacing && <button data-act="plan-next" disabled={!!locked} title={locked} onClick={onNext}>Lập kế hoạch tháng khác</button>}
            {!readOnly && !replacing && <button data-act="replace" disabled={!!locked} title={locked} onClick={onReplace}>Lập kế hoạch thay thế</button>}
          </span>
        </div>
        <Bar value={p.assigned} total={p.target} />
        <div className="muted small">Đã giao {num(p.assigned)}/{num(p.target)} · hoàn thành {num(p.completed)} · còn {num(p.remaining)} chưa giao</div>
        <div className="table-wrap"><table className="dt" data-table="by-site">
          <thead><tr><th>Website</th><th className="num">Mục tiêu</th><th className="num">Đã giao</th><th className="num">Hoàn thành</th></tr></thead>
          <tbody>{(p.by_site || []).filter(only).map((s) => <tr key={s.site_id}><td>{siteLabel(sites, s.site_id)}</td><td className="num">{num(s.target)}</td><td className="num">{num(s.assigned)}</td><td className="num">{num(s.completed)}</td></tr>)}</tbody>
        </table></div>
      </section>
      <section className="card stack" data-section="projects">
        <h3>Dự án đã tạo ({projects.length})</h3>
        {projects.length === 0 ? <div className="muted">Chưa giao bài nào.</div> : (
          <div className="table-wrap"><table className="dt" data-table="projects">
            <thead><tr><th>Dự án</th><th>Nhân viên</th><th>Tháng</th><th className="num">Số bài</th><th>Trạng thái</th></tr></thead>
            <tbody>{projects.map((r) => <tr key={r.id}><td><a className="text" href={urls.project_url.replace('__ID__', r.id)}>{r.name}</a></td><td>{r.writer || '—'}</td><td>{monthLabel(r.month)}</td><td className="num">{num(r.tasks)}</td><td>{r.archived ? 'Đã lưu trữ' : 'Đang làm'}</td></tr>)}</tbody>
          </table></div>
        )}
      </section>
      {dropped.length > 0 && (
        <details className="card" data-section="dropped"><summary>{num(dropped.length)} bài đã giao nhưng bị hủy hoặc xóa trong dự án</summary>
          <div className="muted small">Các bài này vẫn tính là đã giao và không tự quay lại kế hoạch.</div>
          <ul className="small">{dropped.map((d) => <li key={d.task_id}>{siteLabel(sites, d.site_id)} · {KIND[d.kind] || d.kind} · {d.title || 'Bài ' + d.task_id}</li>)}</ul>
        </details>
      )}
    </div>
  );
}
