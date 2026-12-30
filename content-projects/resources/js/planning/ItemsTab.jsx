import React, { useEffect, useMemo, useState } from 'react';
import { STAGE_LABEL, STAGE_PILL, TYPE_LABEL, chunkByPlan, countStages, itemsOf, linkId, workIndex } from './plan-flow.mjs';
import { NoPlan, Pager, num, siteLabel } from './shared';

const KIND = { new: 'Viết mới', rewrite: 'Viết lại' };
const PER_PAGE = 25;
const MAX_LINKS = 5;
const LINK_REJECT = { target_not_available: 'trang đích không còn xuất bản trên website này', self_link: 'bài không tự liên kết tới chính nó', duplicate_target_url: 'trang đích bị trùng', too_many_links: 'tối đa 5 liên kết mỗi bài' };
/** Why an article cannot be handed over even with an approved Idea. */
const HOLD = {
  keyword_open_task: 'Từ khóa đã có bài đang làm trên website này', article_open_task: 'Bài này đang được làm ở một mục khác',
  held: 'Tạm giữ vì trùng chủ đề với website khác', unplaced: 'Chưa có nhân viên còn năng lực', decision: 'Trùng chủ đề giữa các website, chờ quyết định',
};
const FILTERS = { q: '', stage: '', staff: '', kind: '', type: '', hold: '' };

const original = (it) => { const o = it.original || {}; return it.kind === 'rewrite' ? o.title || 'Bài ' + it.object_id : o.phrase || o.title || ''; };
const fold = (s) => String(s || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/gi, 'd').toLowerCase();

function withWork(items, workPlan) {
  const work = workIndex(workPlan);
  const open = new Set(((workPlan && workPlan.exceptions) || []).filter((e) => e.severity === 'blocking' && !e.decision).map((e) => e.key));
  const names = new Map(((workPlan && workPlan.writers) || []).map((w) => [Number(w.id), w.name]));
  return items.map((it) => {
    const w = work.get(it.site_id + ':' + it.ref);
    // A handed-over article belongs to the employee of its Content Project, no longer to the plan.
    const own = it.handed_to || null;
    const staff = own ? own.staff_id : w ? Number(w.staff_id || w.writer_id || 0) : 0;
    const hold = !w ? '' : w.status !== 'planned' ? w.status : (w.exception_keys || []).some((k) => open.has(k)) ? 'decision' : HOLD[w.refusal] ? w.refusal : '';
    return { ...it, work: w || null, staff, staffName: (own && own.staff_name) || names.get(staff) || '', hold };
  });
}

/** Every article of the plan: read, correct, approve or leave out. Nothing is handed over here. */
export function ItemsTab(ctx) {
  const { board, plans, workPlan, sites, siteId, transport, reload, busy, run, readOnly, locked, setTab, setPicked: sendPicked, urls } = ctx;
  const [f, setF] = useState(FILTERS);
  const [page, setPage] = useState(1);
  const [picked, setPicked] = useState(() => new Set());
  const [open, setOpen] = useState(null);
  const all = useMemo(() => withWork(itemsOf(plans, siteId || null), workPlan), [plans, workPlan, siteId]);
  const counts = useMemo(() => countStages(all), [all]);
  const staff = useMemo(() => [...new Map(all.filter((i) => i.staff).map((i) => [i.staff, i.staffName])).entries()].sort((a, b) => a[1].localeCompare(b[1], 'vi')), [all]);
  const shown = useMemo(() => all.filter((i) => (!f.stage || i.stage === f.stage) && (!f.staff || i.staff === Number(f.staff)) && (!f.kind || i.kind === f.kind) && (!f.type || (i.content_type || 'unknown') === f.type)
    && (!f.hold || (f.hold === 'any' ? !!i.hold : i.hold === f.hold))
    && (!f.q || fold([original(i), (i.proposal || {}).title, (i.proposal || {}).primary_keyword, i.cluster].join(' ')).includes(fold(f.q)))), [all, f]);
  useEffect(() => { setPage(1); setPicked(new Set()); }, [f, siteId]);
  if (!board.session || board.phase === 'analyzing') return <NoPlan {...ctx} />;
  if (!plans) return <div className="card muted">Đang tải danh sách bài…</div>;

  const pages = Math.max(1, Math.ceil(shown.length / PER_PAGE));
  const at = Math.min(page, pages);
  const rows = shown.slice((at - 1) * PER_PAGE, at * PER_PAGE);
  const canPick = (i) => !readOnly && ['missing', 'review', 'approved', 'excluded'].includes(i.stage);
  const selected = shown.filter((i) => picked.has(i.key) && canPick(i));
  const of = (...s) => selected.filter((i) => s.includes(i.stage));
  const pageKeys = rows.filter(canPick).map((i) => i.key);
  const pageOn = pageKeys.length > 0 && pageKeys.every((k) => picked.has(k));
  const toggle = (keys, on) => setPicked((s) => { const n = new Set(s); keys.forEach((k) => (on ? n.add(k) : n.delete(k))); return n; });
  const off = !!busy || !!locked;
  const set = (k) => (e) => setF({ ...f, [k]: e.target.value });

  /** One call per plan and website; the list is read again also after an error, because part may be saved. */
  const bulk = (name, list, fn, done) => run(name, async () => {
    const res = [];
    try {
      for (const site of [...new Set(list.map((i) => i.site_id))]) for (const part of chunkByPlan(list.filter((i) => i.site_id === site))) res.push(await fn(part, site));
    } finally { await reload(); }
    setPicked(new Set());
    return res;
  }, done);
  const approve = (list) => bulk('approve', list, (p, site) => transport.approveBulk(p.planRef, p.refs, site), (r) => {
    const skipped = r.flatMap((x) => x.skipped || []);
    return 'Đã duyệt ' + r.reduce((n, x) => n + Number(x.approved || 0), 0) + ' Idea' + (skipped.length ? ', bỏ qua ' + skipped.length + ' (' + skipped[0].reason + ')' : '') + '.';
  });
  const exclude = (list, on) => bulk('exclude', list, (p, site) => transport.itemsExclude(p.planRef, p.refs, on, site), 'Đã ' + (on ? 'loại ' : 'đưa lại ') + list.length + ' bài.');
  const handable = of('approved').filter((i) => i.work);

  return (
    <section className="card stack" data-panel="items">
      <div className="row between">
        <h3>Bài và Idea ({num(counts.active)})</h3>
        <span className="muted small">{num(counts.missing)} chưa có Idea · {num(counts.review)} chờ duyệt · {num(counts.approved)} đã duyệt · {num(counts.handed)} đã giao</span>
      </div>
      {(readOnly || locked) && <div className="banner warn" data-state="locked">{readOnly || locked}</div>}
      {!readOnly && counts.missing > 0 && <div className="banner info" data-state="waiting-native">{num(counts.missing)} bài chưa có Idea. Agent tạo Idea trong Native Desktop. Bạn cũng có thể mở từng bài và tự viết.</div>}
      <div className="cp-filters" data-panel="filters">
        <label>Tìm<input type="search" value={f.q} onChange={set('q')} placeholder="Tiêu đề, từ khóa, chủ đề" data-filter="q" /></label>
        <label>Trạng thái<select value={f.stage} onChange={set('stage')} data-filter="stage"><option value="">Tất cả</option>{Object.keys(STAGE_LABEL).filter((k) => counts[k] > 0).map((k) => <option key={k} value={k}>{STAGE_LABEL[k]} ({counts[k]})</option>)}</select></label>
        <label>Nhân viên<select value={f.staff} onChange={set('staff')} data-filter="staff"><option value="">Tất cả</option>{staff.map(([id, name]) => <option key={id} value={id}>{name}</option>)}</select></label>
        <label>Công việc<select value={f.kind} onChange={set('kind')} data-filter="kind"><option value="">Tất cả</option><option value="new">Viết mới</option><option value="rewrite">Viết lại</option></select></label>
        <label>Loại<select value={f.type} onChange={set('type')} data-filter="type"><option value="">Tất cả</option>{[...new Set(all.map((i) => i.content_type || 'unknown'))].map((t) => <option key={t} value={t}>{TYPE_LABEL[t] || t}</option>)}</select></label>
        <label>Vướng mắc<select value={f.hold} onChange={set('hold')} data-filter="hold"><option value="">Tất cả</option><option value="any">Có vướng mắc</option>{Object.entries(HOLD).filter(([k]) => all.some((i) => i.hold === k)).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></label>
        {Object.values(f).some(Boolean) && <button className="link" onClick={() => setF(FILTERS)}>Bỏ lọc</button>}
      </div>
      <div className="table-wrap">
        <table className="dt cp-items" data-table="items">
          <thead><tr>
            <th className="c-pick"><input type="checkbox" aria-label="Chọn cả trang" data-act="pick-page" checked={pageOn} disabled={!pageKeys.length} onChange={() => toggle(pageKeys, !pageOn)} /></th>
            <th>Bài</th><th className="c-site">Website</th><th className="c-kind">Công việc</th><th className="c-staff">Nhân viên</th><th className="c-state">Trạng thái</th><th className="c-act" />
          </tr></thead>
          <tbody>
            {rows.map((it) => {
              const p = it.proposal || {};
              const isOpen = open === it.key;
              return (
                <React.Fragment key={it.key}>
                  <tr data-item={it.key} data-stage={it.stage} data-hold={it.hold}>
                    <td><input type="checkbox" aria-label={'Chọn ' + (p.title || original(it))} checked={picked.has(it.key)} disabled={!canPick(it)} onChange={() => toggle([it.key], !picked.has(it.key))} /></td>
                    <td><b>{it.stage === 'missing' ? original(it) : p.title || original(it)}</b><div className="small muted">Từ khóa: {p.primary_keyword || '—'}{it.cluster ? ' · Chủ đề: ' + it.cluster : ''}</div></td>
                    <td className="small">{siteLabel(sites, it.site_id)}</td>
                    <td className="small">{KIND[it.kind] || it.kind}<div className="muted">{TYPE_LABEL[it.content_type] || 'Chưa rõ loại'}</div></td>
                    <td className="small" data-field="staff">{it.staffName || '—'}{it.handed_to ? <div><a className="text" href={urls.project_url.replace('__ID__', it.handed_to.project_id)} data-act="open-project">Mở dự án</a></div>
                      : it.staffName ? <div className="muted">dự kiến{it.work && it.work.priority ? ' · ' + it.work.priority : ''}</div> : null}</td>
                    <td><span className={'pill ' + STAGE_PILL[it.stage]}>{STAGE_LABEL[it.stage]}</span>{it.hold && !['handed', 'excluded'].includes(it.stage) && <div className="small danger-text">{HOLD[it.hold] || it.hold}</div>}</td>
                    <td><button className="link" data-act="item-open" aria-expanded={isOpen} onClick={() => setOpen(isOpen ? null : it.key)}>{isOpen ? 'Đóng' : !readOnly && ['missing', 'review', 'approved'].includes(it.stage) ? (it.stage === 'missing' ? 'Viết Idea' : 'Sửa') : 'Xem'}</button></td>
                  </tr>
                  {isOpen && <tr data-panel="item-detail"><td colSpan={7}><Editor key={it.key + (it.approved_at || '')} it={it} {...ctx} off={off} urls={urls} onClose={() => setOpen(null)} /></td></tr>}
                </React.Fragment>
              );
            })}
            {rows.length === 0 && <tr><td colSpan={7} className="muted">Không có bài nào khớp bộ lọc.</td></tr>}
          </tbody>
        </table>
      </div>
      <div className="cp-actions">
        <Pager page={at} pages={pages} total={shown.length} unit="bài" onPage={setPage} />
        {!readOnly && (
          <>
            <span className="muted small">Đã chọn {num(selected.length)}{shown.length > rows.length && pageOn && selected.length < shown.filter(canPick).length ? <> · <button className="link" data-act="pick-all" onClick={() => toggle(shown.filter(canPick).map((i) => i.key), true)}>chọn cả {num(shown.filter(canPick).length)} bài đang lọc</button></> : null}</span>
            <button className="primary" data-act="approve" disabled={off || !of('review').length} title={locked || (of('review').length ? '' : 'Chọn Idea đang chờ duyệt')} onClick={() => approve(of('review'))}>Duyệt {num(of('review').length)} Idea</button>
            <button data-act="exclude" disabled={off || !of('missing', 'review', 'approved').length} title="Bỏ bài khỏi kế hoạch, có thể đưa lại" onClick={() => exclude(of('missing', 'review', 'approved'), true)}>Loại {num(of('missing', 'review', 'approved').length)}</button>
            {of('excluded').length > 0 && <button data-act="include" disabled={off} onClick={() => exclude(of('excluded'), false)}>Đưa lại {num(of('excluded').length)}</button>}
            <button data-act="to-handoff" disabled={!!busy || !handable.length || board.phase !== 'deploying'} title={board.phase !== 'deploying' ? 'Duyệt kế hoạch trước khi giao bài' : handable.length ? '' : 'Chọn bài đã duyệt Idea trong tháng này'} onClick={() => { sendPicked(handable.map((i) => i.work.key)); setTab('handoff'); }}>Giao {num(handable.length)} bài đã chọn</button>
          </>
        )}
      </div>
    </section>
  );
}

function Editor({ it, transport, reload, run, off, readOnly, onClose, urls }) {
  const p = it.proposal || {};
  const editable = !readOnly && ['missing', 'review', 'approved'].includes(it.stage);
  const own = (it.embed_links || []).filter((l) => linkId(l)).map((l) => ({ article_id: linkId(l), anchor: l.anchor || l.anchor_hint || '', title: l.target_title || l.target_url, url: l.target_url }));
  const [d, setD] = useState({ title: p.title || '', primary_keyword: p.primary_keyword || '', description: p.description || '', writing_direction: p.writing_direction || '', instruction: it.brief || '', content_type: it.content_type || 'article', product_type: p.product_type || '', product_info: p.product_info || '' });
  const [links, setLinks] = useState(own);
  const set = (k) => ({ value: d[k], disabled: !editable, 'data-field': k, onChange: (e) => setD({ ...d, [k]: e.target.value }) });
  const isNew = it.kind !== 'rewrite';
  const product = d.content_type === 'product';
  const why = !d.title.trim() ? 'Nhập tiêu đề' : !d.primary_keyword.trim() ? 'Nhập từ khóa chính' : !d.description.trim() ? 'Nhập Idea' : '';
  const save = (approveAfter) => run('edit', async () => {
    try {
    const { content_type: type, product_type: pt, product_info: info, ...text } = d;
    const typed = isNew && (type !== (it.content_type || 'article') || (product && (pt !== (p.product_type || '') || info !== (p.product_info || ''))));
    const r = await transport.itemEdit(it.planRef, it.ref, { ...text, ...(typed ? { content_type: type, ...(product ? { product_type: pt, product_info: info } : {}) } : {}) }, it.site_id);
    // An article without an Idea becomes one only when its text is saved as a proposal; approving stays a separate decision.
    if (it.stage === 'missing') await transport.saveProposal(it.planRef, it.ref, (r.item && r.item.proposal) || text, it.site_id);
    const l = JSON.stringify(links) !== JSON.stringify(own) ? await transport.setLinks(it.planRef, it.site_id, it.ref, links.map((x) => ({ article_id: x.article_id, anchor: x.anchor }))) : null;
    if (approveAfter) {
      const a = await transport.approveBulk(it.planRef, [it.ref], it.site_id);
      if (!Number(a.approved || 0)) throw new Error('Đã lưu Idea nhưng chưa duyệt được: ' + (((a.skipped || [])[0] || {}).reason || 'máy chủ không nhận') + '.');
    }
    return l || {};
    } finally { await reload(); }
  }, (l) => (l.rejected && l.rejected.length ? 'Đã lưu. Không gắn được ' + l.rejected.length + ' liên kết: ' + (LINK_REJECT[l.rejected[0].reason] || l.rejected[0].reason) + '.' : approveAfter ? 'Đã lưu và duyệt Idea.' : 'Đã lưu Idea.')).then((x) => { if (x !== null) onClose(); });

  return (
    <div className="cp-editor" data-form="idea">
      <div className="wide row small">
        <span className="muted">{isNew ? 'Từ khóa gốc:' : 'Bài gốc:'}</span>
        {isNew ? <span>{original(it)}</span> : <a className="text" href={urls.article_url.replace('__ID__', it.object_id)} target="_blank" rel="noreferrer" data-act="open-article">{original(it)}</a>}
        {p.reason && <span className="muted">· Lý do chọn: {p.reason}</span>}
        {it.hold && <span className="danger-text">· {HOLD[it.hold] || it.hold}</span>}
      </div>
      <label className="field">Tiêu đề<input {...set('title')} /></label>
      <label className="field">Từ khóa chính<input {...set('primary_keyword')} /></label>
      <label className="field">Idea<textarea rows={4} {...set('description')} /></label>
      <label className="field">Hướng viết<textarea rows={4} {...set('writing_direction')} /></label>
      <label className="field wide">Brief cho nhân viên<textarea rows={3} {...set('instruction')} /></label>
      <label className="field">Loại nội dung
        <select {...set('content_type')} disabled={!editable || !isNew} title={isNew ? '' : 'Theo trang hiện có, không đổi được'}>{(isNew ? ['article', 'product'] : [it.content_type || 'unknown']).map((t) => <option key={t} value={t}>{TYPE_LABEL[t] || t}</option>)}</select>
      </label>
      {product && isNew && <label className="field">Loại sản phẩm (Product Type)<input {...set('product_type')} placeholder="Ví dụ: Balo laptop" /></label>}
      {product && isNew && <label className="field wide">Mô tả sản phẩm cho ảnh (Gallery Description)<textarea rows={3} {...set('product_info')} placeholder="Chất liệu, kích thước, màu, quy cách in" /></label>}
      <div className="wide"><Links links={links} setLinks={setLinks} editable={editable} load={() => transport.linkTargets(it.planRef, it.site_id, it.ref)} /></div>
      {editable && (
        <div className="wide row">
          <button className="primary" data-act="idea-save" disabled={off || !!why} title={why} onClick={() => save(false)}>Lưu Idea</button>
          {it.stage !== 'approved' && <button data-act="idea-save-approve" disabled={off || !!why} title={why} onClick={() => save(true)}>Lưu và duyệt</button>}
          <button className="link" onClick={onClose}>Bỏ qua</button>
          {why && <span className="muted small">{why}</span>}
        </div>
      )}
    </div>
  );
}

function Links({ links, setLinks, editable, load }) {
  const [found, setFound] = useState(null);
  const free = found && found.targets ? found.targets.filter((t) => !links.some((l) => l.article_id === t.article_id)) : [];
  const find = () => { setFound({ loading: true }); load().then((r) => setFound({ targets: r.targets || [], note: r.status === 'link_map_unavailable' ? 'Website chưa có dữ liệu liên kết nội bộ.' : '' }), (e) => setFound({ targets: [], note: e.message })); };
  if (!editable && !links.length) return null;
  return (
    <div className="stack tight" data-form="links">
      <span className="small muted">Liên kết nội bộ ({links.length}/{MAX_LINKS})</span>
      {links.map((l) => (
        <div className="row pf-link" key={l.article_id}>
          <input aria-label="Chữ gắn liên kết" value={l.anchor} disabled={!editable} onChange={(e) => setLinks(links.map((x) => (x === l ? { ...x, anchor: e.target.value } : x)))} />
          <span className="small" title={l.url}>→ {l.title}</span>
          {editable && <button className="link" onClick={() => setLinks(links.filter((x) => x !== l))}>Bỏ</button>}
        </div>
      ))}
      {editable && links.length < MAX_LINKS && (!found ? <div><button className="link" onClick={find}>Tìm trang để liên kết</button></div> : found.loading ? <span className="small muted">Đang tìm…</span> : free.length ? (
        <select aria-label="Thêm liên kết" value="" onChange={(e) => { const t = free.find((x) => String(x.article_id) === e.target.value); if (t) setLinks([...links, { article_id: t.article_id, anchor: t.anchor_hint || t.title, title: t.title, url: t.url }]); }}>
          <option value="">Thêm trang cần liên kết…</option>{free.map((t) => <option key={t.article_id} value={t.article_id}>{t.title}</option>)}
        </select>
      ) : <span className="small muted">{found.note || 'Không còn trang phù hợp.'}</span>)}
    </div>
  );
}
