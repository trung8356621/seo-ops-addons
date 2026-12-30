import React, { useEffect, useMemo, useState } from 'react';
import { WorkPlanPanel } from './WorkPlanPanel';
import { handoffRows, reasonCounts } from './plan-flow.mjs';
import { NoPlan, Pager, fmtTime, monthLabel, num, siteLabel } from './shared';

const KIND = { new: 'Viết mới', rewrite: 'Viết lại' };

/** Staff draft of the month, then the hand-over of a part of it. */
export function HandoffTab(ctx) {
  const { board, workPlan, workError, transport, sites, reload, setWorkPlan, readOnly, locked } = ctx;
  if (!board.session || board.phase === 'analyzing') return <NoPlan {...ctx} />;
  if (['cancelled', 'superseded'].includes(board.phase)) return <div className="card muted" data-state="read-only">{readOnly}</div>;
  return (
    <div className="stack" data-panel="handoff-tab">
      {(readOnly || locked) && <div className="banner warn" data-state="locked">{readOnly || locked}</div>}
      {board.phase === 'review' && <div className="banner info row between" data-state="not-approved"><span>Duyệt kế hoạch trước khi giao bài. Bảng phân công dưới đây là bản nháp.</span><button onClick={() => ctx.setTab('plan')}>Đến bước duyệt</button></div>}
      {board.phase === 'deploying' && workPlan && <Handoff {...ctx} />}
      <WorkPlanPanel transport={transport} sessionRef={board.session.session_ref} sites={sites} locked={!!(readOnly || locked)} plan={workPlan} error={workError} reload={reload} onPlan={setWorkPlan} />
    </div>
  );
}

/**
 * Choose employees (or the articles picked in "Bài và Idea") → preview → confirm. The confirm button sends the hash of the
 * preview: exactly the listed articles are handed over, a second click creates nothing, and a change by another Manager
 * refuses the whole part.
 */
function Handoff({ transport, board, workPlan, sites, siteId, busy, run, reload, readOnly, locked, picked, setPicked, urls, setTab }) {
  const sessionRef = board.session.session_ref;
  const month = workPlan.month;
  const [staff, setStaff] = useState([]);
  const [preview, setPreview] = useState(null);
  const [result, setResult] = useState(null);
  const rows = useMemo(() => handoffRows(workPlan, siteId), [workPlan, siteId]);
  useEffect(() => { setPreview(null); }, [workPlan, siteId, picked]);
  const chosen = staff.filter((id) => rows.some((r) => r.id === id));
  const names = new Map((workPlan.writers || []).map((w) => [Number(w.id), w]));
  const selection = picked.length ? { month, item_keys: picked } : { month, staff_ids: chosen, ...(siteId ? { site_ids: [siteId] } : {}) };
  const selectable = rows.filter((r) => r.ready > 0).map((r) => r.id);
  const allOn = selectable.length > 0 && selectable.every((id) => chosen.includes(id));
  const off = !!busy || !!readOnly || !!locked;
  const parts = ((board.handoffs || {})[month] || []);
  const projects = new Map(((board.progress || {}).projects || []).map((p) => [p.id, p]));

  const doPreview = () => run('handoff-preview', async () => { setResult(null); const p = await transport.sessionHandoffPreview(sessionRef, selection); setPreview(p); return p; });
  const confirm = () => run('handoff', async () => {
    try {
      const r = await transport.sessionHandoff(sessionRef, selection, preview.hash);
      setStaff([]);
      setPicked([]);
      setResult(r);
      return r;
    } finally {
      // Also after an error: the answer may have been lost, or the plan changed. Read the real state again.
      setPreview(null);
      await reload();
    }
  });

  return (
    <section className="card stack" data-section="handoff">
      <h3>Giao bài tháng {monthLabel(month)}</h3>
      {result && (
        <div className="banner ok stack tight" role="status" data-state="handoff-done">
          <b>{result.replayed ? 'Phần này đã được giao trước đó:' : 'Đã giao'} {num(result.assigned)} bài cho {num((result.by_staff || []).length)} nhân viên.</b>
          <span>{(result.by_staff || []).map((s) => s.staff_name + ': ' + num(s.new) + ' viết mới, ' + num(s.rewrite) + ' viết lại').join(' · ')}</span>
          <span className="row">Mở dự án: {(result.project_ids || []).map((id) => <a key={id} className="text" data-project={id} href={urls.project_url.replace('__ID__', id)}>{(projects.get(id) || {}).name || 'Dự án ' + id}</a>)}</span>
          {result.remaining != null && <span>Còn {num(result.remaining)} bài trong bảng phân công tháng này.</span>}
        </div>
      )}
      {picked.length > 0 ? (
        <div className="banner row between" data-state="picked"><span>Phạm vi: {num(picked.length)} bài đã chọn trong Bài và Idea.</span><button className="link" onClick={() => setPicked([])}>Chọn theo nhân viên</button></div>
      ) : (
        <div className="table-wrap">
          <table className="dt" data-table="handoff-staff">
            <thead><tr><th><label className="row"><input type="checkbox" aria-label="Chọn tất cả nhân viên" checked={allOn} disabled={off || !selectable.length} onChange={() => { setPreview(null); setStaff(allOn ? [] : selectable); }} />Nhân viên</label></th><th>Website</th><th className="num">Giao được ngay</th><th className="num">Trong kế hoạch</th><th className="num">Năng lực còn</th></tr></thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id} data-staff={r.id}>
                  <td><label className="row"><input type="checkbox" checked={chosen.includes(r.id)} disabled={off || r.ready === 0} title={r.ready === 0 ? 'Chưa có bài nào đủ điều kiện giao' : ''} onChange={() => { setPreview(null); setStaff(chosen.includes(r.id) ? staff.filter((v) => v !== r.id) : [...staff, r.id]); }} />{r.name}</label></td>
                  <td className="small">{r.sites.map((s) => siteLabel(sites, s)).join(', ')}</td>
                  <td className="num"><b>{num(r.ready)}</b></td><td className="num">{num(r.planned)}</td><td className="num">{num((names.get(r.id) || {}).capacity_remaining)}</td>
                </tr>
              ))}
              {rows.length === 0 && <tr><td colSpan={5} className="muted">Không còn bài chờ giao trong phạm vi này.</td></tr>}
            </tbody>
          </table>
        </div>
      )}
      {!preview && (
        <div className="row">
          <button className="primary" data-act="handoff-preview" disabled={off || (!picked.length && !chosen.length)} onClick={doPreview}>Xem trước phần giao</button>
          {!picked.length && !chosen.length && <span className="muted small">{selectable.length ? 'Chọn ít nhất một nhân viên.' : <>Chưa có bài nào đủ điều kiện. <button className="link" onClick={() => setTab('items')}>Duyệt Idea</button></>}</span>}
        </div>
      )}
      {preview && <Preview preview={preview} sites={sites} writers={names} busy={off} onConfirm={confirm} onClose={() => setPreview(null)} />}
      {parts.length > 0 && (
        <details data-section="handoff-parts"><summary>Các lần đã giao ({parts.length})</summary>
          <ul className="small">{parts.map((p, n) => <li key={p.at + n}>{fmtTime(p.at)}: {num(p.assigned)} bài · {(p.by_staff || []).map((s) => s.staff_name).join(', ')}</li>)}</ul>
        </details>
      )}
    </section>
  );
}

function Preview({ preview, sites, writers, busy, onConfirm, onClose }) {
  const [page, setPage] = useState(1);
  const size = 20;
  const pages = Math.max(1, Math.ceil(preview.items.length / size));
  const blocked = preview.blockers.length > 0;
  return (
    <div className="stack" data-state="handoff-confirm">
      <h4>Sẽ giao {num(preview.items.length)} bài, còn lại {num(preview.remaining)} trong bảng phân công</h4>
      {preview.blockers.map((b) => <div key={b.key} className="banner danger">{b.message}</div>)}
      {preview.by_staff.length > 0 && (
        <div className="table-wrap"><table className="dt" data-table="preview-staff">
          <thead><tr><th>Nhân viên</th><th className="num">Viết mới</th><th className="num">Viết lại</th><th className="num">Tổng</th><th className="num">Năng lực còn sau khi giao</th></tr></thead>
          <tbody>{preview.by_staff.map((s) => { const cap = (writers.get(Number(s.staff_id)) || {}).capacity_remaining; return <tr key={s.staff_id}><td>{s.staff_name}</td><td className="num">{num(s.new)}</td><td className="num">{num(s.rewrite)}</td><td className="num">{num(s.new + s.rewrite)}</td><td className="num">{cap == null ? '—' : num(cap - s.new - s.rewrite)}</td></tr>; })}</tbody>
        </table></div>
      )}
      {preview.not_ready.length > 0 && (
        <details data-field="handoff-not-ready" open={preview.items.length === 0}>
          <summary>Chưa giao được {num(preview.not_ready.length)} bài</summary>
          <ul className="small">{reasonCounts(preview.not_ready).map((g) => <li key={g.message}>{g.message}: {num(g.count)} bài<ul>{preview.not_ready.filter((i) => i.message === g.message).slice(0, 5).map((i) => <li key={i.key} className="muted">{i.title || i.keyword} · {siteLabel(sites, i.site_id)}</li>)}</ul></li>)}</ul>
        </details>
      )}
      {preview.items.length > 0 && (
        <>
          <div className="table-wrap"><table className="dt" data-table="preview-items">
            <thead><tr><th>Bài</th><th>Website</th><th>Công việc</th><th>Nhân viên</th></tr></thead>
            <tbody>{preview.items.slice((page - 1) * size, page * size).map((i) => <tr key={i.key} data-key={i.key}><td>{i.title || i.keyword}</td><td className="small">{siteLabel(sites, i.site_id)}</td><td className="small">{KIND[i.kind] || i.kind}</td><td className="small">{i.staff_name}</td></tr>)}</tbody>
          </table></div>
          <Pager page={page} pages={pages} total={preview.items.length} unit="bài" onPage={setPage} />
        </>
      )}
      <div className="row">
        <button className="primary" data-act="handoff-confirm" disabled={busy || blocked || !preview.items.length} onClick={onConfirm}>Giao {num(preview.items.length)} bài</button>
        <button className="link" disabled={busy} onClick={onClose}>Chọn lại</button>
        <span className="muted small">Tạo dự án và nhiệm vụ cho nhân viên. Không tự viết bài, không tạo ảnh, không đăng website.</span>
      </div>
    </div>
  );
}
