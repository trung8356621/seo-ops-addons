import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { Readable } from './Readable';
import { plainText } from './readable-text.mjs';
import { Pager, dayLabel, errText, fmtTime, num, siteLabel } from './shared';

const CLAIM = { verified_fact: ['Dữ kiện', 'pill-ok'], inference: ['Nhận định', ''], assumption: ['Giả định', 'pill-partial'], missing_evidence: ['Thiếu bằng chứng', 'pill-danger'] };
const STATUS = { review: ['Chờ duyệt', 'pill-partial'], approved: ['Đã duyệt', 'pill-ok'], rejected: ['Đã từ chối', 'pill-danger'], cancelled: ['Đã hủy', ''], superseded: ['Đã thay thế', ''] };
const statusOf = (s) => STATUS[s] || ['Đang chờ Native', 'pill-partial'];
/** A revision that is open but still says what the report in use says: being edited, nothing to approve. */
const EDITING = ['Đang chỉnh sửa', ''];
const isEditing = (session) => !!session && session.status === 'review' && session.has_changes === false;
const DECISION = { skip: 'Đã bỏ qua', keep: 'Đã giữ nguyên', reopen: 'Đã mở lại' };
const PER_PAGE = 20;

/** Market Research per group of websites: read the report, decide its findings, approve it. Research itself runs in Native. */
export function ResearchTab(ctx) {
  const { transport, sites, siteId } = ctx;
  const [data, setData] = useState(null);
  const [notices, setNotices] = useState([]);
  const [error, setError] = useState('');
  const [open, setOpen] = useState(null);
  const load = useCallback(async () => {
    try { const [o, n] = await Promise.all([transport.research('overview'), transport.research('notices').catch(() => ({ notices: [] }))]); setData(o); setNotices(n.notices || []); setError(''); } catch (e) { setError(errText(e)); }
  }, [transport]);
  useEffect(() => { load(); }, [load]);
  if (!data) return <div className="card muted">{error || 'Đang tải nghiên cứu…'}</div>;
  const clusters = (data.clusters || []).filter((c) => !siteId || c.sites.some((s) => Number(s.site_id) === Number(siteId)));
  return (
    <div className="stack" data-panel="research">
      {error && <div className="banner danger">{error}</div>}
      {notices.map((n) => <div key={n.notice_id} className="banner warn row between"><span>{n.message}</span><button className="link" onClick={() => ctx.run('notice', async () => { await transport.researchAct('notice-dismiss', { notice_id: n.notice_id }); await load(); return true; })}>Ẩn</button></div>)}
      {clusters.length === 0 && <div className="card muted">Website chưa thuộc nhóm ngành nào. Gán nhóm ngành trong Native.</div>}
      {clusters.map((c) => {
        const session = c.open_session || c.latest_session;
        const snap = c.current_snapshot;
        const key = c.industry_context_key;
        const first = c.sites[0] && c.sites[0].site_id;
        return (
          <section key={key} className="card stack" data-cluster={key}>
            <div className="row between"><h3>{c.name}</h3><span className="row">{snap && <span className="pill pill-ok">Đang dùng báo cáo v{snap.version}, {dayLabel(snap.approved_at)}</span>}{session && c.open_session && <span className={'pill ' + (isEditing(session) ? EDITING : statusOf(session.status))[1]}>{(isEditing(session) ? EDITING : statusOf(session.status))[0]}</span>}</span></div>
            <div className="muted small">{c.sites.map((s) => s.domain || siteLabel(sites, s.site_id)).join(', ')}</div>
            {!snap && !session && <div className="banner info" data-state="waiting-native">Chưa có nghiên cứu. Chạy Nghiên cứu thị trường trong Native Desktop.</div>}
            {c.open_session && c.open_session.status !== 'review' && <div className="banner info" data-state="waiting-native">Phiên nghiên cứu đang chờ Agent trong Native. Báo cáo hiện ở đây khi có kết quả.</div>}
            <div className="row">
              {session && <button className={session.status === 'review' && !isEditing(session) ? 'primary' : ''} data-act="report-open" onClick={() => setOpen({ key, ref: session.session_ref })}>{isEditing(session) ? 'Xem bản đang sửa' : session.status === 'review' ? 'Xem và duyệt báo cáo' : 'Xem phiên gần nhất'}</button>}
              {snap && <button data-act="snapshot-open" onClick={() => setOpen({ key, snapshot: snap.snapshot_ref })}>Xem báo cáo đang dùng</button>}
              {(snap || session) && <button className="link" data-act="research-history" onClick={() => setOpen({ key, history: first })}>Lịch sử</button>}
              {open && open.key === key && <button className="link" onClick={() => setOpen(null)}>Đóng</button>}
            </div>
            {open && open.key === key && (open.history ? <History {...ctx} site={open.history} onOpen={(v) => setOpen({ key, ...v })} /> : <Report key={open.ref || open.snapshot} {...ctx} target={open} onChanged={load} />)}
          </section>
        );
      })}
    </div>
  );
}

function History({ transport, site, onOpen }) {
  const [h, setH] = useState(null);
  const [error, setError] = useState('');
  useEffect(() => { transport.research('history', { site_id: site }).then(setH, (e) => setError(errText(e))); }, [transport, site]);
  if (!h) return <div className="muted">{error || 'Đang tải lịch sử…'}</div>;
  return (
    <div className="table-wrap"><table className="dt" data-table="research-history">
      <thead><tr><th>Loại</th><th>Ngày</th><th>Trạng thái</th><th /></tr></thead>
      <tbody>
        {h.snapshots.map((s) => <tr key={s.snapshot_ref}><td>Báo cáo v{s.version}</td><td>{dayLabel(s.approved_at)}</td><td>{s.current ? 'Đang dùng' : 'Bản cũ'}</td><td><button className="link" onClick={() => onOpen({ snapshot: s.snapshot_ref })}>Xem</button></td></tr>)}
        {h.sessions.map((s) => <tr key={s.session_ref}><td>Phiên nghiên cứu</td><td>{dayLabel(s.created_at)}</td><td>{statusOf(s.status)[0]}</td><td><button className="link" onClick={() => onOpen({ ref: s.session_ref })}>Xem</button></td></tr>)}
      </tbody>
    </table></div>
  );
}

/** One report, from a session (decisions possible) or from an approved version (read only). */
function Report({ transport, sites, target, run, busy, onChanged, reload }) {
  const [d, setD] = useState(null);
  const [error, setError] = useState('');
  const [f, setF] = useState({ claim: '', decision: '', q: '' });
  const [page, setPage] = useState(1);
  const [open, setOpen] = useState(null);
  const [ask, setAsk] = useState('');
  const [note, setNote] = useState('');
  const load = useCallback(async () => {
    try {
      if (target.snapshot) { const s = (await transport.research('snapshot', { snapshot_ref: target.snapshot })).snapshot; setD({ result: s.content.research || s.content, snapshot: s, review_decisions: [] }); } else setD(await transport.research('session', { session_ref: target.ref }));
      setError('');
    } catch (e) { setError(errText(e)); }
  }, [transport, target.snapshot, target.ref]);
  useEffect(() => { load(); }, [load]);
  const findings = useMemo(() => Object.entries((d && d.result && d.result.sections) || {}).flatMap(([section, s]) => (s.findings || []).map((x) => ({ ...x, uid: section + '/' + x.key, section: s.label || section }))), [d]);
  const decisions = useMemo(() => { const m = new Map(); for (const r of (d && d.review_decisions) || []) { const c = m.get(r.finding) || {}; c[r.decision === 'keep' ? 'keep' : 'skip'] = r; m.set(r.finding, c); } return m; }, [d]);
  useEffect(() => { setPage(1); }, [f]);
  if (!d) return <div className="muted">{error || 'Đang tải báo cáo…'}</div>;
  const s = d.session;
  if (!d.result) return <div className="banner info" data-state="waiting-native">Phiên này chưa có kết quả. Agent gửi kết quả từ Native.</div>;
  const reviewing = s && s.status === 'review';
  const unchanged = reviewing && !!d.draft && d.draft.has_changes === false;
  const deciding = s && ['review', 'rejected'].includes(s.status);
  const skipped = (x) => { const c = decisions.get(x.uid); return !!(c && c.skip && c.skip.decision === 'skip'); };
  const kept = (x) => { const c = decisions.get(x.uid); return !!(c && c.keep); };
  const shown = findings.filter((x) => (!f.claim || x.claim_type === f.claim) && (!f.q || plainText(x.statement).toLowerCase().includes(f.q.toLowerCase())) && (!f.decision || (f.decision === 'skip' ? skipped(x) : f.decision === 'keep' ? kept(x) : !skipped(x) && !kept(x))));
  const pages = Math.max(1, Math.ceil(shown.length / PER_PAGE));
  const sources = new Map((d.result.sources || []).map((x) => [x.ref, x]));
  const count = (k) => findings.filter((x) => x.claim_type === k).length;
  const decide = (x, decision) => run('decision', async () => {
    const r = await transport.researchAct('review-decision', { session_ref: s.session_ref, decision, items: [{ finding: x.uid, expected_revision: x.revision, reason: note.trim() || undefined }] });
    const bad = (r.results || []).find((v) => !v.ok);
    await load();
    if (bad) throw new Error(bad.message);
    setNote('');
    return r;
  }, DECISION[decision] + ' phát hiện.');
  const act = (action, body, ok) => run('research', async () => { await transport.researchAct(action, { session_ref: s.session_ref, ...body }); setAsk(''); setNote(''); await load(); await onChanged(); await reload(); return true; }, ok);
  const missing = count('missing_evidence');
  const opinions = (d.opinions || []).filter((o) => o.state === 'open').length;
  return (
    <div className="stack" data-section="report" data-status={s ? s.status : 'snapshot'}>
      {error && <div className="banner danger">{error}</div>}
      <Readable text={d.result.summary} />
      <div className="row small muted"><span>Ngày nghiên cứu {dayLabel(d.result.research_date)}</span><span>· {num(findings.length)} phát hiện</span><span>· {num(sources.size)} nguồn</span>{(d.number_warnings || []).length > 0 && <span className="danger-text">· {num(d.number_warnings.length)} số liệu chưa khớp nguồn</span>}</div>
      <div className="cp-filters">
        <label>Tìm<input type="search" value={f.q} onChange={(e) => setF({ ...f, q: e.target.value })} /></label>
        <label>Loại<select value={f.claim} data-filter="claim" onChange={(e) => setF({ ...f, claim: e.target.value })}><option value="">Tất cả</option>{Object.entries(CLAIM).map(([k, [l]]) => <option key={k} value={k}>{l} ({count(k)})</option>)}</select></label>
        {deciding && <label>Quyết định<select value={f.decision} onChange={(e) => setF({ ...f, decision: e.target.value })}><option value="">Tất cả</option><option value="none">Chưa quyết định</option><option value="skip">Đã bỏ qua</option><option value="keep">Giữ nguyên</option></select></label>}
      </div>
      <div className="table-wrap"><table className="dt" data-table="findings">
        <thead><tr><th>Phát hiện</th><th>Loại</th><th className="num">Nguồn</th><th>Quyết định</th><th /></tr></thead>
        <tbody>
          {shown.slice((page - 1) * PER_PAGE, page * PER_PAGE).map((x) => {
            const isOpen = open === x.uid;
            const [label, cls] = CLAIM[x.claim_type] || [x.claim_type, ''];
            const c = decisions.get(x.uid) || {};
            return (
              <React.Fragment key={x.uid}>
                <tr data-finding={x.uid}><td><Readable text={x.statement} /><div className="small muted">{x.section}{(x.site_ids || []).length ? ' · ' + x.site_ids.map((id) => siteLabel(sites, id)).join(', ') : ''}</div></td><td><span className={'pill ' + cls}>{label}</span></td><td className="num">{num((x.evidence_refs || []).length)}</td><td className="small">{skipped(x) ? 'Đã bỏ qua' : kept(x) ? 'Giữ nguyên' : '—'}</td><td><button className="link" data-act="finding-open" aria-expanded={isOpen} onClick={() => { setOpen(isOpen ? null : x.uid); setNote(''); }}>{isOpen ? 'Đóng' : 'Xem'}</button></td></tr>
                {isOpen && <tr data-panel="finding"><td colSpan={5}><div className="stack tight">
                  {x.missing && <div className="small"><b>Còn thiếu:</b> {x.missing.reason || x.missing.what || x.missing.note || [].concat(x.missing.capability || []).join(', ')}</div>}
                  {(x.evidence_refs || []).length > 0 ? <ul className="small">{x.evidence_refs.map((r) => { const v = sources.get(typeof r === 'string' ? r : r.ref) || {}; return <li key={typeof r === 'string' ? r : r.ref}>{/^https?:\/\//.test(v.url || '') ? <a className="text" href={v.url} target="_blank" rel="noreferrer noopener">{v.title || v.url}</a> : v.title || v.publisher || 'Dữ liệu nội bộ'}{v.excerpt ? <div className="muted">{v.excerpt}</div> : null}</li>; })}</ul> : <div className="small muted">Không có nguồn kèm theo.</div>}
                  {Object.values(c).map((r) => <div key={r.decision} className="small muted">{DECISION[r.decision]} lúc {fmtTime(r.at)}{r.reason ? ': ' + r.reason : ''}</div>)}
                  {deciding && <div className="row"><input style={{ maxWidth: 340 }} aria-label="Lý do" placeholder="Lý do (không bắt buộc)" value={note} onChange={(e) => setNote(e.target.value)} />
                    {!skipped(x) ? <button data-act="finding-skip" disabled={!!busy} onClick={() => decide(x, 'skip')}>Bỏ qua</button> : <button data-act="finding-reopen" disabled={!!busy} onClick={() => decide(x, 'reopen')}>Mở lại</button>}
                    {!kept(x) && !skipped(x) && <button data-act="finding-keep" disabled={!!busy} onClick={() => decide(x, 'keep')}>Giữ nguyên</button>}
                    <span className="small muted">Kiểm tra lại bằng Agent chạy trong Native.</span></div>}
                </div></td></tr>}
              </React.Fragment>
            );
          })}
          {shown.length === 0 && <tr><td colSpan={5} className="muted">Không có phát hiện nào khớp bộ lọc.</td></tr>}
        </tbody>
      </table></div>
      <Pager page={Math.min(page, pages)} pages={pages} total={shown.length} unit="phát hiện" onPage={setPage} />
      {reviewing && (
        <div className="stack tight" data-section="report-decision">
          {unchanged && <div className="banner info" data-state="nothing-to-approve">Bản sửa này chưa có gì khác báo cáo đang dùng nên chưa cần duyệt. Các quyết định trên từng phát hiện vẫn được giữ. Muốn bỏ bản sửa, chọn Đóng bản sửa trong Native.</div>}
          {missing > 0 && !unchanged && <div className="banner warn">{num(missing)} phát hiện còn thiếu bằng chứng. Khi duyệt, các phát hiện này vẫn giữ nhãn thiếu bằng chứng và không dùng làm dữ kiện.</div>}
          {opinions > 0 && !unchanged && <div className="banner warn" data-state="open-opinions">{num(opinions)} phát hiện đang có ý kiến chưa xử lý. Bạn vẫn duyệt được: báo cáo dùng nội dung hiện tại, các ý kiến vẫn được giữ. Xem và xử lý ý kiến trong Native.</div>}
          {!ask ? <div className="row">{!unchanged && <button className="primary" data-act="report-approve" disabled={!!busy} onClick={() => setAsk('approve')}>Duyệt báo cáo</button>}<button data-act="report-changes" disabled={!!busy} onClick={() => setAsk('changes')}>Yêu cầu sửa</button></div> : (
            <div className="row banner"><input style={{ maxWidth: 420 }} aria-label="Ghi chú" placeholder={ask === 'changes' ? 'Nội dung cần sửa' : 'Ghi chú (không bắt buộc)'} value={note} onChange={(e) => setNote(e.target.value)} />
              {ask === 'approve' ? <button className="primary" data-act="report-approve-yes" disabled={!!busy} onClick={() => act('approve', { draft_hash: (d.draft || {}).draft_hash, ...(note.trim() ? { note: note.trim() } : {}) }, 'Đã duyệt báo cáo. Định hướng đang dùng giữ nguyên cho đến khi bạn đổi.')}>Duyệt báo cáo</button> : <button className="primary" disabled={!!busy || !note.trim()} onClick={() => act('request-changes', { note: note.trim() }, 'Đã gửi yêu cầu sửa. Agent xử lý trong Native.')}>Gửi yêu cầu</button>}
              <button className="link" onClick={() => setAsk('')}>Đóng</button></div>
          )}
        </div>
      )}
      {s && s.status === 'rejected' && <div><button data-act="report-reopen" disabled={!!busy} onClick={() => act('reopen', {}, 'Đã mở lại báo cáo để duyệt.')}>Mở lại để duyệt</button></div>}
    </div>
  );
}
