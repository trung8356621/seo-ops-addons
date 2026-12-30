import React, { useCallback, useEffect, useState } from 'react';
import { Bar, errText, monthLabel, num, shiftMonth as shift } from './shared';

const STATUS = { available: ['Còn năng lực', 'pill-ok'], full: ['Đã đủ', 'pill-partial'], excluded: ['Không tính', ''] };
const status = (w) => (w.status === 'available' && w.planned > 0 && w.remaining === 0 ? ['Kín theo kế hoạch', 'pill-partial'] : STATUS[w.status] || STATUS.excluded);

/** Capacity of the staff per month and the two rules every new plan starts from. */
export function CapacityTab({ transport, board, month: planMonth, urls, busy, run, reload }) {
  const [month, setMonth] = useState(planMonth || (board.today || '').slice(0, 7));
  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const load = useCallback(async () => { setError(''); try { setData(await transport.schedule(month)); } catch (e) { setData(null); setError(errText(e)); } }, [transport, month]);
  useEffect(() => { load(); }, [load]);
  return (
    <div className="stack" data-panel="capacity">
      <section className="card stack">
        <div className="row between">
          <div className="row"><button aria-label="Tháng trước" onClick={() => setMonth(shift(month, -1))}>‹</button><h3 data-field="capacity-month">Tháng {monthLabel(month)}</h3><button aria-label="Tháng sau" onClick={() => setMonth(shift(month, 1))}>›</button></div>
          {data && <span className="pill">{data.is_future ? 'Dự kiến' : data.is_current ? 'Tháng hiện tại' : 'Đã qua'}</span>}
        </div>
        {error && <div className="banner danger row between"><span>{error}</span><button onClick={load}>Thử lại</button></div>}
        {!data && !error && <div className="muted">Đang tải…</div>}
        {data && (
          <>
            {data.usage_available === false && <div className="banner danger">{data.usage_error || 'Chưa xác định được năng lực đã dùng, nên chưa giao bài được.'}</div>}
            <div className="pl-facts">
              <div><span className="muted small">Tổng năng lực</span><b>{num(data.capacity)}</b></div><div><span className="muted small">Đã giao</span><b>{num(data.assigned)}</b></div>
              <div><span className="muted small">Kế hoạch còn cần</span><b>{num(data.planned)}</b></div><div><span className="muted small">Trống sau kế hoạch</span><b data-field="free">{num(data.remaining == null ? null : Math.max(0, data.remaining - (data.planned || 0)))}</b></div>
            </div>
            <Bar value={data.assigned} total={data.capacity} />
            {data.unplaced > 0 && <div className="banner warn">{num(data.unplaced)} bài vượt năng lực còn trống của tháng.</div>}
            <div className="table-wrap"><table className="dt" data-table="staff">
              <thead><tr><th>Nhân viên</th><th className="num">Định mức</th><th className="num">Đã giao</th><th className="num">Dự kiến giao</th><th className="num">Còn lại</th><th>Dự án</th><th>Trạng thái</th></tr></thead>
              <tbody>
                {data.writers.map((w) => { const [label, cls] = status(w); return (
                  <tr key={w.id} data-staff={w.id}><td>{w.name || 'Nhân viên ' + w.id}</td><td className="num">{num(w.capacity)}</td><td className="num">{num(w.assigned)}</td><td className="num">{num(w.planned)}</td><td className="num">{num(w.remaining)}</td>
                    <td className="small">{w.projects.length ? w.projects.map((p) => <div key={p.id}><a className="text" href={urls.project_url.replace('__ID__', p.id)}>{p.name}</a> ({num(p.tasks)})</div>) : '—'}</td><td><span className={'pill ' + cls}>{label}</span></td></tr>); })}
                {data.writers.length === 0 && <tr><td colSpan={7} className="muted">Chưa có nhân viên.</td></tr>}
              </tbody>
            </table></div>
          </>
        )}
      </section>
      <Rules transport={transport} busy={busy} run={run} onSaved={async () => { await load(); await reload(); }} />
    </div>
  );
}

/** Owner settings shared with Native. Both values are shown and saved together, so neither changes unseen. */
function Rules({ transport, busy, run, onSaved }) {
  const [saved, setSaved] = useState(null);
  const [d, setD] = useState(null);
  const read = (r) => { const s = r.settings || r; setSaved(s); setD({ projects: s.projects_per_writer_month, percent: s.new_percent }); };
  useEffect(() => { transport.settings().then(read, () => {}); }, [transport]);
  if (!d) return null;
  const per = saved.articles_per_project;
  const ok = d.percent !== '' && d.percent >= 0 && d.percent <= 100 && d.projects !== '' && d.projects >= 0 && d.projects <= 20;
  const changed = Number(d.projects) !== saved.projects_per_writer_month || Number(d.percent) !== saved.new_percent;
  return (
    <section className="card stack" data-section="rules">
      <h3>Quy tắc chung</h3>
      <div className="cp-filters">
        <label>Số dự án mỗi nhân viên / tháng<input type="number" min="0" max="20" value={d.projects} data-field="projects" onChange={(e) => setD({ ...d, projects: e.target.value })} /></label>
        <label>Tỷ lệ viết mới (%)<input type="number" min="0" max="100" value={d.percent} data-field="new-percent" onChange={(e) => setD({ ...d, percent: e.target.value })} /></label>
        <button className="primary" data-act="settings-save" disabled={!!busy || !ok || !changed} onClick={() => run('settings', async () => { read(await transport.saveSettings({ projects_per_writer_month: Number(d.projects), new_percent: Number(d.percent), rewrite_percent: 100 - Number(d.percent), site_weights: saved.site_weights || {} })); await onSaved(); return true; }, 'Đã lưu quy tắc. Áp dụng cho Web và Native.')}>Lưu quy tắc</button>
      </div>
      <div className="muted small">Định mức chung: {num(Number(d.projects) * per)} bài mỗi nhân viên ({num(per)} bài một dự án). Nhân viên có định mức riêng giữ số riêng. Viết lại: {num(100 - Number(d.percent))}%.</div>
    </section>
  );
}
