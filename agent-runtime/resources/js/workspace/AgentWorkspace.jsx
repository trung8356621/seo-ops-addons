import { useEffect, useMemo, useState } from 'react';
import {
    Activity, ArrowLeft, BadgeCheck, ChartNoAxesCombined, Compass, ExternalLink, FolderKanban, Gauge, LayoutDashboard,
    ListOrdered, Lock, Network, PenLine, RefreshCw, ScanSearch, Search, Send, Sparkles, Tags, TriangleAlert, WandSparkles,
} from 'lucide-react';
import { AgentWidget } from '../widget/AgentWidget.jsx';
import {
    chatPreset, filterAgents, groupByCategory, partitionAgents, resolveAvailability, scopeForSite, STATE_LABELS, TYPE_LABELS, workflowHref,
} from './workspaceModel.js';
import './agent-workspace.css';

const ICONS = {
    Activity, BadgeCheck, ChartNoAxesCombined, Compass, FolderKanban, Gauge, LayoutDashboard, ListOrdered, Network,
    PenLine, RefreshCw, ScanSearch, Send, Sparkles, Tags, WandSparkles,
};

function AgentIcon({ name, size = 20 }) {
    const Icon = ICONS[name] || Sparkles;
    return <Icon size={size} aria-hidden="true" />;
}

function readAgentFromUrl() {
    if (typeof window === 'undefined') return '';
    return new URLSearchParams(window.location.search).get('agent') || '';
}

function writeAgentToUrl(agentId) {
    if (typeof window === 'undefined') return;
    const url = new URL(window.location.href);
    if (agentId) url.searchParams.set('agent', agentId);
    else url.searchParams.delete('agent');
    window.history.replaceState(null, '', url.toString());
}

function AgentCard({ agent, onOpen }) {
    const state = agent.resolved?.state || 'available';
    const disabled = state === 'unauthorized' || state === 'dependency_missing';
    return (
        <button
            type="button"
            className={`aw-card is-${agent.type} is-${state}`}
            onClick={() => onOpen(agent.id)}
            disabled={disabled}
            data-agent-id={agent.id}
            aria-label={agent.name_vi}
        >
            <span className="aw-card__head">
                <span className="aw-card__icon"><AgentIcon name={agent.icon} /></span>
                <span className="aw-card__titles">
                    <span className="aw-card__name">{agent.name_vi}</span>
                    <span className="aw-card__en">{agent.name}</span>
                </span>
            </span>
            <span className="aw-card__desc">{agent.description}</span>
            {agent.tasks?.length ? (
                <span className="aw-card__example">Ví dụ: “{agent.tasks[0].prompt}”</span>
            ) : agent.workflows?.length ? (
                <span className="aw-card__example">Mở: {agent.workflows.map((flow) => flow.label).join(' · ')}</span>
            ) : null}
            <span className="aw-card__foot">
                <span className={`aw-badge is-type-${agent.type}`}>{TYPE_LABELS[agent.type] || agent.type}</span>
                {state !== 'available' ? (
                    <span className={`aw-badge is-state-${state}`}>{state === 'unauthorized' ? <Lock size={11} aria-hidden="true" /> : null}{STATE_LABELS[state]}</span>
                ) : null}
                <span className="aw-card__ids">{(agent.catalog_ids || []).join(' · ')}</span>
            </span>
        </button>
    );
}

function CategorySection({ group, onOpen }) {
    return (
        <section className="aw-group" aria-labelledby={`aw-group-${group.id}`}>
            <h3 id={`aw-group-${group.id}`} className="aw-group__title">{group.label}<span>{group.agents.length}</span></h3>
            <div className="aw-grid">
                {group.agents.map((agent) => <AgentCard key={agent.id} agent={agent} onOpen={onOpen} />)}
            </div>
        </section>
    );
}

function BacklogPanel({ backlog }) {
    const [open, setOpen] = useState(false);
    if (!backlog || !backlog.totals) return null;
    return (
        <section className="aw-backlog">
            <button type="button" className="aw-backlog__toggle" aria-expanded={open} onClick={() => setOpen((value) => !value)}>
                Backlog nội bộ (quản trị) — Master Catalog {backlog.total} ý tưởng
            </button>
            {open ? (
                <div className="aw-backlog__body">
                    <p>Đây là trạng thái đối chiếu catalog với source, không phải Agent đang chạy. Chi tiết: AGENT_CATALOG_MAPPING.csv / DEFERRED_BACKLOG.md.</p>
                    <ul className="aw-backlog__totals">
                        {Object.entries(backlog.totals).map(([status, count]) => (
                            <li key={status}><strong>{count}</strong> {status}</li>
                        ))}
                    </ul>
                    {Array.isArray(backlog.foundations) ? (
                        <ul className="aw-backlog__foundations">
                            {backlog.foundations.map((item) => <li key={item.id}><strong>{item.id}</strong> {item.label} — mở khóa {item.agents} ý tưởng</li>)}
                        </ul>
                    ) : null}
                </div>
            ) : null}
        </section>
    );
}

function AgentDetail({ agent, siteId, sites, endpoints, onBack, onSite }) {
    const availability = resolveAvailability(agent, siteId);
    const preset = useMemo(() => chatPreset(agent), [agent]);
    const scope = scopeForSite(sites, siteId);
    const hostContext = useMemo(() => ({
        appKey: 'seo-ops',
        scope,
        capabilities: ['turn', 'model-input'],
        principalId: endpoints.principalId,
    }), [scope.ref, endpoints.principalId]);

    return (
        <div className="aw-detail" data-agent-detail={agent.id}>
            <aside className="aw-detail__info">
                <button type="button" className="aw-back" onClick={onBack}><ArrowLeft size={14} aria-hidden="true" /> Tất cả Agent</button>
                <div className="aw-detail__head">
                    <span className="aw-card__icon is-large"><AgentIcon name={agent.icon} size={24} /></span>
                    <div>
                        <h2>{agent.name_vi}</h2>
                        <p className="aw-muted">{agent.name} · {(agent.catalog_ids || []).join(', ')}</p>
                    </div>
                </div>
                <span className={`aw-badge is-type-${agent.type}`}>{TYPE_LABELS[agent.type]}</span>
                <p>{agent.description}</p>
                <dl className="aw-facts">
                    <dt>Chính sách</dt>
                    <dd>{agent.execution_policy === 'read_only' ? 'Chỉ đọc — không thay đổi dữ liệu' : 'Chuyển sang workflow hiện có — thao tác ghi cần quyền và xác nhận trong workflow'}</dd>
                    <dt>Kết quả</dt>
                    <dd>{agent.output_contract}</dd>
                </dl>
                {agent.workflows?.length ? (
                    <div className="aw-workflows">
                        <h4>{agent.type === 'shortcut' ? 'Màn hình liên quan' : 'Workflow hiện có'}</h4>
                        {agent.workflows.map((flow) => (
                            <a key={flow.id} className="aw-workflow" href={workflowHref(flow.path, siteId)} data-workflow-id={flow.id}>
                                <span><strong>{flow.label}</strong><small>{flow.description}</small></span>
                                <ExternalLink size={14} aria-hidden="true" />
                            </a>
                        ))}
                    </div>
                ) : null}
                {agent.limitations?.length ? (
                    <div className="aw-limits">
                        <h4><TriangleAlert size={13} aria-hidden="true" /> Giới hạn</h4>
                        <ul>{agent.limitations.map((item) => <li key={item}>{item}</li>)}</ul>
                    </div>
                ) : null}
            </aside>
            <section className="aw-detail__main">
                {availability.state !== 'available' ? (
                    <div className={`aw-state is-${availability.state}`} role="status">
                        <strong>{STATE_LABELS[availability.state]}</strong>
                        <span>{availability.reason}</span>
                        {availability.state === 'needs_site' ? (
                            <select aria-label="Chọn website" value="" onChange={(event) => onSite(Number(event.target.value) || null)}>
                                <option value="">Chọn website…</option>
                                {sites.map((site) => <option key={site.id} value={site.id}>{site.domain}</option>)}
                            </select>
                        ) : null}
                    </div>
                ) : preset ? (
                    <div className="aw-chat">
                        <AgentWidget
                            key={`${agent.id}:${scope.ref}`}
                            hostContext={hostContext}
                            projectsUrl={endpoints.projectsUrl}
                            turnUrl={endpoints.turnUrl}
                            threadsUrl={endpoints.threadsUrl}
                            copyUrl={endpoints.copyUrl}
                            modelDebugApplyUrl={endpoints.modelDebugApplyUrl}
                            draftIntakeUrl={endpoints.draftIntakeUrl}
                            csrf={endpoints.csrf}
                            mode="embedded"
                            agentPreset={preset}
                        />
                        <p className="aw-note">Câu hỏi ngoài phạm vi Agent vẫn được Agent Runtime chung xử lý trong cùng quyền; Agent không tự chuyển sang thao tác ghi dữ liệu.</p>
                    </div>
                ) : (
                    <div className="aw-handoff">
                        <h3>{agent.type === 'shortcut' ? 'Lối tắt tới màn hình hiện có' : 'Thực hiện qua workflow hiện có'}</h3>
                        <ol>
                            <li>Website: <strong>{scope.type === 'site' ? scope.label : 'chưa chọn (dùng bộ chọn site của màn hình đích)'}</strong></li>
                            <li>Mở workflow bên trái; dữ liệu và quyền giữ nguyên như khi dùng trực tiếp.</li>
                            <li>Mọi thao tác ghi (tạo dự án, sinh nội dung, duyệt, xuất bản) đều cần bạn xác nhận trong workflow đó.</li>
                        </ol>
                    </div>
                )}
            </section>
        </div>
    );
}

export function AgentWorkspace({ workspace, endpoints }) {
    const agents = workspace?.agents || [];
    const categories = workspace?.categories || [];
    const sites = workspace?.sites || [];
    const [siteId, setSiteId] = useState(workspace?.current_site_id || (sites.length === 1 ? sites[0].id : null));
    const [query, setQuery] = useState('');
    const [category, setCategory] = useState('all');
    const [selectedId, setSelectedId] = useState(() => {
        const fromUrl = readAgentFromUrl();
        return agents.some((agent) => agent.id === fromUrl) ? fromUrl : '';
    });

    useEffect(() => { writeAgentToUrl(selectedId); }, [selectedId]);

    const selected = agents.find((agent) => agent.id === selectedId) || null;
    const filtered = filterAgents(agents, { query, category });
    const { ready, blocked } = partitionAgents(filtered, siteId);
    const usedCategories = categories.filter((item) => agents.some((agent) => agent.category === item.id));

    return (
        <div className="aw-root">
            <header className="aw-header">
                <div>
                    <h1>Agent Workspace</h1>
                    <p className="aw-muted">Chọn Agent theo nghiệp vụ. Agent dùng dữ liệu và workflow sẵn có của SEO-OPS, trong phạm vi quyền của bạn.</p>
                </div>
                <label className="aw-site">
                    <span>Website</span>
                    <select value={siteId || ''} onChange={(event) => setSiteId(Number(event.target.value) || null)} aria-label="Website">
                        <option value="">Chưa chọn website</option>
                        {sites.map((site) => <option key={site.id} value={site.id}>{site.domain}</option>)}
                    </select>
                </label>
            </header>

            {selected ? (
                <AgentDetail
                    agent={selected}
                    siteId={siteId}
                    sites={sites}
                    endpoints={endpoints}
                    onBack={() => setSelectedId('')}
                    onSite={setSiteId}
                />
            ) : (
                <>
                    <div className="aw-toolbar">
                        <label className="aw-search">
                            <Search size={15} aria-hidden="true" />
                            <input
                                type="search"
                                value={query}
                                placeholder="Tìm Agent, nhiệm vụ hoặc mã catalog…"
                                onChange={(event) => setQuery(event.target.value)}
                                aria-label="Tìm Agent"
                            />
                        </label>
                        <div className="aw-chips" role="tablist" aria-label="Nhóm Agent">
                            <button type="button" role="tab" aria-selected={category === 'all'} className={category === 'all' ? 'is-active' : ''} onClick={() => setCategory('all')}>Tất cả</button>
                            {usedCategories.map((item) => (
                                <button key={item.id} type="button" role="tab" aria-selected={category === item.id} className={category === item.id ? 'is-active' : ''} onClick={() => setCategory(item.id)}>{item.label}</button>
                            ))}
                        </div>
                    </div>

                    {ready.length === 0 && blocked.length === 0 ? (
                        <p className="aw-empty">Không có Agent phù hợp với bộ lọc.</p>
                    ) : null}

                    {ready.length ? (
                        <div className="aw-section" data-section="ready">
                            <h2 className="aw-section__title">Agent khả dụng</h2>
                            {groupByCategory(ready, categories).map((group) => <CategorySection key={group.id} group={group} onOpen={setSelectedId} />)}
                        </div>
                    ) : null}

                    {blocked.length ? (
                        <div className="aw-section is-blocked" data-section="blocked">
                            <h2 className="aw-section__title">Cần thiết lập hoặc thiếu dữ liệu</h2>
                            <div className="aw-grid">
                                {blocked.map((agent) => <AgentCard key={agent.id} agent={agent} onOpen={setSelectedId} />)}
                            </div>
                        </div>
                    ) : null}

                    <BacklogPanel backlog={workspace?.internal_backlog} />
                </>
            )}
        </div>
    );
}
