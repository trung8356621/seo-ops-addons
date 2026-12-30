import React from 'react';
import { fmt } from './format';
import { shortNum } from './seo-intelligence.mjs';

export function errText(e) {
  return (e && e.message) || 'Lỗi không xác định';
}

export function fmtTime(value) {
  if (!value) return '—';
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return String(value);
  return d.toLocaleString('vi-VN', { hour12: false });
}

export function ageSeconds(value) {
  if (!value) return null;
  const t = new Date(value).getTime();
  return Number.isNaN(t) ? null : Math.max(0, Math.round((Date.now() - t) / 1000));
}

export function siteLabel(sites, id) {
  const hit = (sites || []).find((s) => Number(s.id) === Number(id));
  return hit ? hit.domain : ('Website ' + id);
}

/** YYYY-MM moved by a number of months. */
export function shiftMonth(m, by) {
  if (!m) return '';
  const [y, mm] = String(m).split('-').map(Number);
  return new Date(Date.UTC(y, mm - 1 + by, 1)).toISOString().slice(0, 7);
}

/** YYYY-MM → MM/YYYY. */
export function monthLabel(m) {
  if (!m) return '—';
  const [y, mm] = String(m).split('-');
  return mm ? mm + '/' + y : String(m);
}

export function dayLabel(d) {
  if (!d) return '—';
  const [y, m, day] = String(d).slice(0, 10).split('-');
  return day ? day + '/' + m + '/' + y : String(d);
}

export function num(v) {
  return v == null ? '—' : fmt(Number(v));
}

export const STEP_STATUS = {
  pending: ['Chờ xử lý', ''],
  running: ['Đang thực hiện', 'pill-partial'],
  waiting: ['Đang thực hiện', 'pill-partial'],
  done: ['Hoàn thành', 'pill-ok'],
  attention: ['Cần xử lý', 'pill-partial'],
  failed: ['Thất bại', 'pill-danger'],
  blocked: ['Bị chặn', 'pill-danger'],
};

export function StepPill({ status }) {
  const [label, cls] = STEP_STATUS[status] || STEP_STATUS.pending;
  return <span className={'pill ' + cls} data-step-status={status}>{label}</span>;
}

export function Bar({ value, total }) {
  const pct = total > 0 ? Math.max(0, Math.min(100, Math.round((Number(value || 0) / total) * 100))) : 0;
  return <div className="si-progress" title={pct + '%'}><div style={{ width: pct + '%' }} /></div>;
}

/** Short status line shared by every tab: error, notice, busy. */
export function StatusLine({ error, notice, busy }) {
  return (
    <>
      {error && <div className="banner danger pl-status" role="alert" data-error="planning">{error}</div>}
      {notice && <div className="banner ok pl-status" role="status" data-notice="planning">{notice}</div>}
      {busy && <div className="muted small" data-loading="planning">Đang xử lý…</div>}
    </>
  );
}

/** Wrap an async action with busy/error/notice handling. */
export function useAction() {
  const [busy, setBusy] = React.useState('');
  const [error, setError] = React.useState(null);
  const [notice, setNotice] = React.useState('');
  const running = React.useRef(false);
  const run = React.useCallback(async (key, fn, ok) => {
    if (running.current) return null; // a double click is one action
    running.current = true;
    setBusy(key);
    setError(null);
    setNotice('');
    try {
      const result = await fn();
      if (ok) setNotice(typeof ok === 'function' ? ok(result) : ok);
      return result;
    } catch (e) {
      setError(errText(e));
      return null;
    } finally {
      running.current = false;
      setBusy('');
    }
  }, []);
  return { busy, error, notice, run, setError, setNotice };
}

/** "Xuất báo cáo": read-only ZIP (Markdown + JSON) of one plan, built by the server. */
export function ExportButton({ transport, sessionRef, label = 'Xuất báo cáo' }) {
  if (!sessionRef) return null;
  return <a className="btn" data-act="session-export" href={transport.exportUrl(sessionRef)} title="Tệp ZIP gồm Markdown và JSON để nghiệm thu. Chỉ đọc.">{label}</a>;
}

/** Page numbers under a long table. */
export function Pager({ page, pages, total, unit, onPage }) {
  if (pages <= 1) return <div className="muted small">{num(total)} {unit}</div>;
  return (
    <div className="row" data-panel="pager">
      <button disabled={page <= 1} onClick={() => onPage(page - 1)} aria-label="Trang trước">‹</button>
      <span className="small">Trang {page}/{pages} · {num(total)} {unit}</span>
      <button disabled={page >= pages} onClick={() => onPage(page + 1)} aria-label="Trang sau">›</button>
    </div>
  );
}

/** Owner-wide monthly bars from the backend read model. No sample data: empty and error states instead. */
export function MonthlyChart({ rows, metric, failed }) {
  if (failed) return <div className="chart-empty" data-state="error">Không đọc được số liệu theo tháng. Bảng website bên dưới vẫn dùng được.</div>;
  const data = Array.isArray(rows) ? rows : [];
  if (data.length === 0 || data.every((r) => !Number(r[metric] || 0))) {
    return <div className="chart-empty" data-state="empty">Chưa có số liệu theo tháng. Đồng bộ 12 tháng để lấy dữ liệu.</div>;
  }
  const max = Math.max(1, ...data.map((r) => Number(r[metric] || 0)));
  const W = 640; const H = 190; const padL = 46; const top = 10;
  const bw = (W - padL - 6) / data.length;
  const color = metric === 'clicks' ? '#4f6bed' : '#18a999';
  return (
    <div className="chart">
      <svg viewBox={`0 0 ${W} ${H + 24}`} role="img" aria-label={'Hiệu suất theo tháng: ' + metric}>
        {[0, 0.5, 1].map((t) => {
          const y = H - t * (H - top);
          return <g key={t}><line x1={padL} x2={W - 4} y1={y} y2={y} className="grid" /><text x={padL - 6} y={y + 3} className="axis" textAnchor="end">{shortNum(max * t)}</text></g>;
        })}
        {data.map((r, i) => {
          const v = Number(r[metric] || 0);
          const h = (v / max) * (H - top);
          const x = padL + i * bw + bw * 0.16;
          const [yy, mm] = String(r.month).split('-');
          return (
            <g key={r.month}>
              <rect x={x} y={H - h} width={bw * 0.68} height={Math.max(h, v > 0 ? 1 : 0)} rx="3" fill={color}>
                <title>{`Tháng ${mm}/${yy}: ${fmt(Number(r.clicks || 0))} clicks${r.impressions == null ? '' : ` · ${fmt(Number(r.impressions))} impressions`}`}</title>
              </rect>
              <text x={x + bw * 0.34} y={H + 15} className="axis" textAnchor="middle">{mm + '/' + String(yy).slice(2)}</text>
            </g>
          );
        })}
      </svg>
    </div>
  );
}

/** Shown by the tabs that need a plan when there is none yet. */
export function NoPlan({ board, setTab }) {
  const analyzing = board.phase === 'analyzing';
  return (
    <section className="card row between" data-state={analyzing ? 'analyzing' : 'no-plan'}>
      <span>{analyzing ? 'Kế hoạch đang được phân tích. Danh sách bài có sau khi phân tích xong.' : 'Chưa có kế hoạch nào đang chạy.'}</span>
      <button onClick={() => setTab('plan')}>{analyzing ? 'Xem tiến độ' : 'Tạo kế hoạch'}</button>
    </section>
  );
}
