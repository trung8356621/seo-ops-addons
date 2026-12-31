import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { WEBSITE_STRATEGY_CRITERIA, directionRows, isRowValid, rowWeightSum } from './direction-rows.mjs';
import { dayLabel, errText, num, siteLabel } from './shared';

/** What a step needs when it is missing, and whether that can be done here. */
const STEP_WORK = {
  industry_context: 'Tạo và cập nhật kiến thức ngành trong Native.',
  website_direction: 'Xem và xác nhận định hướng ở phần Định hướng website bên dưới.',
  master_strategy: 'Agent đề xuất chủ đề trong Native. Duyệt đề xuất ở đây khi có.',
  keyword_foundation: 'Khảo sát, quyết định và áp dụng từ khóa trong Native.',
  dependencies: 'Tự đạt khi các bước trước hoàn tất.',
};

/** Chuẩn bị: is every website ready for a plan, what is missing, and the decisions a Manager can make here. */
export function PrepareTab(ctx) {
  const { transport, board, sites, siteId, run, busy, reload } = ctx;
  const [ready, setReady] = useState(board.prepare || null);
  const [error, setError] = useState('');
  const [open, setOpen] = useState(siteId || 0);
  const load = useCallback(async () => { setError(''); try { setReady(await transport.prepareReadiness()); } catch (e) { setError(errText(e)); } }, [transport]);
  useEffect(() => { load(); }, [load]);
  useEffect(() => { if (siteId) setOpen(siteId); }, [siteId]);
  const changed = async () => { await load(); await reload(); };
  if (!ready) return <div className="card muted">{error || 'Đang kiểm tra…'}</div>;
  const steps = ready.steps || [];
  const rows = (ready.sites || []).filter((s) => !siteId || Number(s.site_id) === Number(siteId));
  const why = (id, key) => (ready.blocking || []).filter((b) => Number(b.site_id) === Number(id) && b.step === key).map((b) => b.message);
  return (
    <div className="stack" data-panel="prepare" data-ready={String(!!ready.ready)}>
      <section className="card stack">
        <div className="row between"><h3>Mức sẵn sàng</h3><span className="row"><span className={'pill ' + (ready.ready ? 'pill-ok' : 'pill-partial')}>{num(ready.ready_site_count)}/{num(ready.site_count)} website sẵn sàng</span><button disabled={!!busy} onClick={() => run('prepare-check', load)}>Kiểm tra lại</button></span></div>
        {error && <div className="banner danger">{error}</div>}
        {!ready.ready && <div className="banner warn">{ready.message} Kế hoạch chỉ tạo được khi mọi website sẵn sàng.</div>}
        <div className="table-wrap">
          <table className="dt" data-table="prepare">
            <thead><tr><th>Website</th>{steps.map((s) => <th key={s.key}>{s.label}</th>)}<th /></tr></thead>
            <tbody>
              {rows.map((s) => (
                <tr key={s.site_id} data-site={s.site_id} className={open === s.site_id ? 'on' : ''}>
                  <td><b>{s.domain || siteLabel(sites, s.site_id)}</b></td>
                  {steps.map((st) => {
                    const c = (s.checks || {})[st.key];
                    const ok = c ? c.ok : null;
                    const reasons = why(s.site_id, st.key);
                    return <td key={st.key} data-step={st.key}>{ok == null ? (st.required === false ? <span className="pill">Không bắt buộc</span> : '—') : <span className={'pill ' + (ok ? 'pill-ok' : 'pill-danger')}>{ok ? 'Đạt' : 'Còn thiếu'}</span>}{reasons.map((r) => <div key={r} className="small muted">{r}</div>)}</td>;
                  })}
                  <td><button className="link" data-act="site-open" aria-expanded={open === s.site_id} onClick={() => setOpen(open === s.site_id ? 0 : s.site_id)}>{open === s.site_id ? 'Đóng' : 'Chi tiết'}</button></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        {steps.some((s) => s.ready === false && STEP_WORK[s.key]) && <ul className="small">{steps.filter((s) => s.ready === false && STEP_WORK[s.key]).map((s) => <li key={s.key}><b>{s.label}:</b> {STEP_WORK[s.key]}</li>)}</ul>}
      </section>
      {open > 0 && <SiteStrategy key={open} site={open} {...ctx} onChanged={changed} />}
      <Directions {...ctx} onChanged={changed} />
    </div>
  );
}

const lines = (t) => String(t || '').split('\n').map((x) => x.trim()).filter(Boolean);

/** Strategy topics with their real number of ideas, the proposal waiting for a decision, and the keyword status. */
function SiteStrategy({ site, transport, sites, run, busy, onChanged }) {
  const [d, setD] = useState(null);
  const [error, setError] = useState('');
  const load = useCallback(async () => {
    try { const [status, strategy] = await Promise.all([transport.foundationStatus(site), transport.strategy(site)]); setD({ status, strategy }); setError(''); } catch (e) { setError(errText(e)); }
  }, [transport, site]);
  useEffect(() => { load(); }, [load]);
  if (!d) return <section className="card muted" data-section="site-strategy">{error || 'Đang tải chiến lược và từ khóa…'}</section>;
  const { status, strategy } = d;
  const init = status.strategy_init || {};
  const additions = init.proposed_additions;
  const first = init.state === 'awaiting_confirm' && init.draft && (init.draft.directions || []).length ? init.draft.directions : null;
  const proposal = first || (additions && (additions.new || []).length ? additions.new : null);
  const warnings = (first ? init.idea_warnings : additions && additions.idea_warnings) || [];
  const topics = ((strategy.active || {}).body || {}).directions || [];
  const active = topics.filter((t) => (t.status || 'active') === 'active');
  const activeWarnings = new Map(((strategy.active || {}).idea_warnings || []).map((w) => [w.direction, w.message]));
  const cov = status.coverage;
  return (
    <section className="card stack" data-section="site-strategy" data-site={site}>
      <h3>{siteLabel(sites, site)}</h3>
      <div className="pl-facts">
        <div><span className="muted small">Chủ đề đang dùng</span><b>{num(active.length)}</b>{strategy.active && <span className="muted small">phiên bản {strategy.active.version}</span>}</div>
        <div data-field="idea-count"><span className="muted small">Ví dụ bài viết</span><b>{num(active.reduce((n, t) => n + (t.content_ideas || []).length, 0))}</b>{activeWarnings.size > 0 && <span className="muted small">{activeWarnings.size} chủ đề có ít hơn 5 ví dụ</span>}</div>
        <div data-field="foundation"><span className="muted small">Kho từ khóa</span><b>{status.keyword_foundation_verified ? 'Đã xác minh' : cov ? 'Đang làm' : 'Chưa có'}</b>{status.verified_at && <span className="muted small">{dayLabel(status.verified_at)}</span>}</div>
        <div><span className="muted small">Từ khóa chờ quyết định</span><b>{num(status.owner_pending)}</b>{status.owner_pending > 0 && <span className="muted small">Quyết định trong Native</span>}</div>
      </div>
      {proposal && <Proposal key={proposal.map((t) => t.name).join('|')} first={!!first} topics={proposal} warnings={warnings} expansion={status.strategy_expansion} busy={busy}
        onConfirm={(dirs) => run('strategy', async () => { await transport.orientationConfirm(site, dirs); await load(); await onChanged(); return true; }, first ? 'Đã xác nhận chiến lược.' : 'Đã thêm chủ đề vào chiến lược.')}
        onDismiss={first ? null : () => run('strategy', async () => { await transport.orientationDismiss(site, 'Bỏ đề xuất trên Web'); await load(); await onChanged(); return true; }, 'Đã bỏ đề xuất. Chủ đề đang dùng giữ nguyên.')} />}
      {!proposal && topics.length === 0 && <div className="banner info" data-state="waiting-native">Chưa có đề xuất chiến lược. Chạy bước này trong Native Desktop.</div>}
      {topics.length > 0 && (
        <details open={!proposal}><summary>Chủ đề đang dùng ({topics.length})</summary>
          <div className="table-wrap"><table className="dt" data-table="topics">
            <thead><tr><th>Chủ đề</th><th>Mục tiêu</th><th className="num">Ví dụ bài viết</th></tr></thead>
            <tbody>{topics.map((t) => <tr key={t.id || t.name}><td><b>{t.name}</b>{t.status === 'paused' && <span className="pill">Tạm dừng</span>}{(t.content_ideas || []).length > 0 && <details className="small"><summary>Xem ví dụ</summary><ul>{t.content_ideas.map((x) => <li key={x}>{x}</li>)}</ul></details>}</td><td className="small">{t.goal || '—'}</td><td className="num">{num((t.content_ideas || []).length)}{activeWarnings.has(t.name) && <div className="small muted">{activeWarnings.get(t.name)}</div>}</td></tr>)}</tbody>
          </table></div>
        </details>
      )}
    </section>
  );
}

/** Topics the Agent proposed: keep or drop each one, correct its examples, then one confirmation. */
function Proposal({ first, topics, warnings, expansion, busy, onConfirm, onDismiss }) {
  const [rows, setRows] = useState(() => topics.map((t) => ({ ...t, selected: t.selected !== false, text: (t.content_ideas || []).join('\n') })));
  const set = (i, v) => setRows(rows.map((r, n) => (n === i ? { ...r, ...v } : r)));
  const kept = rows.filter((r) => r.selected);
  const empty = kept.filter((r) => !lines(r.text).length).length;
  const blocked = !first && expansion && expansion.allowed === false;
  const why = !kept.length ? 'Chọn ít nhất một chủ đề' : empty ? empty + ' chủ đề chưa có ví dụ bài viết' : blocked ? 'Cần hoàn tất kho từ khóa trước khi thêm chủ đề' : '';
  const message = new Map(warnings.map((w) => [w.direction, w.message]));
  return (
    <div className="stack" data-form="strategy-proposal">
      <h4>{first ? 'Chiến lược chờ xác nhận' : 'Chủ đề đề xuất thêm'} ({rows.length})</h4>
      <div className="table-wrap"><table className="dt">
        <thead><tr><th>Dùng</th><th>Chủ đề</th><th style={{ width: '50%' }}>Ví dụ bài viết, mỗi dòng một ví dụ</th></tr></thead>
        <tbody>{rows.map((r, i) => (
          <tr key={r.name}><td><input type="checkbox" aria-label={'Dùng chủ đề ' + r.name} checked={r.selected} onChange={(e) => set(i, { selected: e.target.checked })} /></td>
            <td><b>{r.name}</b><div className="small muted">{r.goal || r.reason}</div>{message.has(r.name) && <div className="small danger-text" data-warning="ideas">{message.get(r.name)}</div>}</td>
            <td><textarea rows={5} aria-label={'Ví dụ bài viết của ' + r.name} value={r.text} onChange={(e) => set(i, { text: e.target.value })} /><span className="small muted">{num(lines(r.text).length)} ví dụ</span></td></tr>
        ))}</tbody>
      </table></div>
      <div className="row">
        <button className="primary" data-act="strategy-confirm" disabled={!!busy || !!why} title={why} onClick={() => onConfirm(rows.map(({ text, ...t }) => ({ ...t, content_ideas: lines(text) })))}>{first ? 'Xác nhận chiến lược' : 'Thêm vào chiến lược'}</button>
        {onDismiss && <button data-act="strategy-dismiss" disabled={!!busy} onClick={onDismiss}>Bỏ đề xuất</button>}
        {why && <span className="muted small">{why}</span>}
      </div>
    </div>
  );
}

const reviewOf = (r) => { const v = r.lifecycle && r.lifecycle.review; return typeof v === 'string' ? v : v && v.state; };
const statusOf = (r) => (r.confirmed ? (reviewOf(r) === 'review_suggested' ? ['Nên xem lại', 'pill-partial'] : ['Đã xác nhận', 'pill-ok']) : r.confirmed_direction ? ['Có thay đổi', 'pill-partial'] : r.direction ? ['Bản nháp', 'pill-partial'] : ['Chưa có', '']);
/** The server saves and confirms a whole group at once, so every website of the group is always sent. */
const payload = (rows) => rows.map((r) => ({
  site_id: r.site_id, direction: r.direction.trim(),
  ...(r.period_priorities.length ? { period_priorities: r.period_priorities } : {}), ...(r.depends_on_gaps.length ? { depends_on_gaps: r.depends_on_gaps } : {}),
  ...(rowWeightSum(r) === 100 ? { criteria: r.criteria.map((c) => ({ id: c.id, direction: String(c.direction || '').trim(), weight: Number(c.weight) })) } : {}),
}));

function Directions(ctx) {
  const { transport } = ctx;
  const [key, setKey] = useState('');
  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const load = useCallback(async () => { try { setData(await transport.industrySummary(key)); setError(''); } catch (e) { setError(errText(e)); } }, [transport, key]);
  useEffect(() => { load(); }, [load]);
  if (error) return <section className="card row between"><span className="danger-text">Không đọc được định hướng website: {error}</span><button onClick={load}>Thử lại</button></section>;
  if (!data) return <section className="card muted">Đang tải định hướng website…</section>;
  const groups = data.industries || [];
  if (!Array.isArray(data.sites)) return <section className="card muted" data-section="directions">Website chưa thuộc nhóm ngành nào. Gán nhóm ngành trong Native.</section>;
  return (
    <section className="card stack" data-section="directions">
      <div className="row between"><h3>Định hướng website</h3>{groups.length > 1 && <select style={{ width: 'auto' }} aria-label="Nhóm ngành" value={key || data.key || groups[0].key} onChange={(e) => setKey(e.target.value)}>{groups.map((g) => <option key={g.key} value={g.key}>{g.name}</option>)}</select>}</div>
      <DirectionGroup key={JSON.stringify(data.sites.map((s) => [s.site_id, s.direction, s.direction_draft, s.direction_confirmed_at]))} {...ctx} groupKey={key || data.key || (groups[0] || {}).key} server={data.sites} reloadGroup={load} />
    </section>
  );
}

function DirectionGroup({ transport, groupKey, server, reloadGroup, onChanged, run, busy }) {
  const base = useMemo(() => directionRows(server), [server]);
  const [rows, setRows] = useState(base);
  const [open, setOpen] = useState(null);
  const [ask, setAsk] = useState(false);
  const dirty = JSON.stringify(rows) !== JSON.stringify(base);
  const invalid = rows.filter((r) => !isRowValid(r));
  const empty = rows.filter((r) => !r.direction.trim());
  const pending = rows.filter((r) => !r.confirmed).length;
  const set = (id, v) => setRows(rows.map((r) => (r.site_id === id ? { ...r, ...v } : r)));
  const setCrit = (r, id, v) => set(r.site_id, { has_criteria: true, criteria: r.criteria.map((c) => (c.id === id ? { ...c, ...v } : c)) });
  const done = async () => { await reloadGroup(); await onChanged(); return true; };
  return (
    <>
      <div className="table-wrap"><table className="dt" data-table="directions">
        <thead><tr><th>Website</th><th>Vai trò</th><th>Trạng thái</th><th /></tr></thead>
        <tbody>{rows.map((r) => {
          const [label, cls] = statusOf(r);
          const isOpen = open === r.site_id;
          return (
            <React.Fragment key={r.site_id}>
              <tr data-direction={r.site_id}><td><b>{r.domain}</b></td><td>{r.direction || <span className="muted">Chưa có định hướng</span>}</td><td><span className={'pill ' + cls}>{label}</span></td>
                <td className="row">{r.confirmed && reviewOf(r) === 'review_suggested' && <button disabled={!!busy} data-act="direction-keep" onClick={() => run('direction', async () => { await transport.directionKeep(groupKey, [r.site_id]); return done(); }, 'Đã giữ định hướng đang dùng.')}>Giữ nguyên</button>}<button className="link" data-act="direction-edit" aria-expanded={isOpen} onClick={() => setOpen(isOpen ? null : r.site_id)}>{isOpen ? 'Đóng' : 'Sửa'}</button></td></tr>
              {isOpen && <tr><td colSpan={4}><div className="cp-editor">
                <label className="field wide">Vai trò của website<textarea rows={2} value={r.direction} data-field="direction" onChange={(e) => set(r.site_id, { direction: e.target.value })} /></label>
                {r.criteria.map((c) => { const def = WEBSITE_STRATEGY_CRITERIA.find((x) => x.id === c.id); return (
                  <div key={c.id} className="wide row pf-link"><span className="small" style={{ flex: '0 0 90px' }} title={def.description}>{def.label}</span><input className="cp-num" style={{ flex: '0 0 84px' }} type="number" min="0" max="100" aria-label={'Tỷ trọng ' + def.label} value={c.weight} onChange={(e) => setCrit(r, c.id, { weight: e.target.value === '' ? '' : Number(e.target.value) })} /><input aria-label={'Hướng ' + def.label} placeholder={def.description} value={c.direction} onChange={(e) => setCrit(r, c.id, { direction: e.target.value })} /></div>); })}
                <div className={'wide small ' + (rowWeightSum(r) === 100 ? 'muted' : 'danger-text')}>Tổng tỷ trọng {num(rowWeightSum(r))}%, cần đúng 100%</div>
              </div></td></tr>}
            </React.Fragment>
          );
        })}</tbody>
      </table></div>
      <div className="row">
        <button data-act="direction-save" disabled={!!busy || !dirty || empty.length > 0} title={empty.length ? empty.length + ' website chưa có vai trò' : ''} onClick={() => run('direction', async () => { await transport.directionSave(groupKey, payload(rows)); return done(); }, 'Đã lưu bản nháp. Định hướng đang dùng chưa thay đổi.')}>Lưu bản nháp</button>
        {(pending > 0 || dirty) && (!ask ? <button className="primary" data-act="direction-confirm" disabled={!!busy || invalid.length > 0} title={invalid.length ? invalid.length + ' website chưa đủ vai trò hoặc tỷ trọng' : ''} onClick={() => setAsk(true)}>Xác nhận định hướng</button> : (
          <span className="row banner warn"><span>Xác nhận cho cả {num(rows.length)} website trong nhóm. Bản cũ được giữ trong lịch sử.</span><button className="primary" data-act="direction-confirm-yes" disabled={!!busy} onClick={() => run('direction', async () => { await transport.directionConfirm(groupKey, payload(rows)); return done(); }, 'Đã xác nhận định hướng website.')}>Xác nhận</button><button className="link" onClick={() => setAsk(false)}>Bỏ qua</button></span>
        ))}
        {invalid.length > 0 && (pending > 0 || dirty) && <span className="muted small">{num(invalid.length)} website chưa đủ vai trò hoặc tỷ trọng.</span>}
      </div>
    </>
  );
}
