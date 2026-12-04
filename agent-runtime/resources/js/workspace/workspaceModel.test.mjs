import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';
import { chatPreset, filterAgents, groupByCategory, partitionAgents, resolveAvailability, scopeForSite, workflowHref } from './workspaceModel.js';
import { normalizeAgentHint, normalizeHostContext } from '../host/hostContext.js';
import { workspacePresetModules } from '../welcome/welcomeQuestions.js';

const definitions = JSON.parse(readFileSync(new URL('../../agent/workspace/agents.json', import.meta.url), 'utf8'));
const agents = definitions.agents.map((agent) => ({
    ...agent,
    availability: agent.required_context.includes('site')
        ? { state: 'needs_site', reason: '', missing: ['site'] }
        : { state: 'available', reason: '', missing: [] },
}));

test('site choice turns needs_site into available but keeps permission blocks', () => {
    const assistant = agents.find((agent) => agent.id === 'seo_assistant');
    assert.equal(resolveAvailability(assistant, null).state, 'needs_site');
    assert.equal(resolveAvailability(assistant, 4).state, 'available');
    const locked = { ...assistant, availability: { state: 'unauthorized', reason: 'x', missing: ['planner'] } };
    assert.equal(resolveAvailability(locked, 4).state, 'unauthorized');
});

test('search is accent-insensitive and covers tasks and catalog ids', () => {
    assert.ok(filterAgents(agents, { query: 'lien ket noi bo' }).some((agent) => agent.id === 'internal_link_analyst'));
    assert.deepEqual(filterAgents(agents, { query: 'OS13' }).map((agent) => agent.id), ['ai_usage_analyst']);
    assert.ok(filterAgents(agents, { query: 'focus keyword' }).some((agent) => agent.id === 'seo_audit_analyst'));
    assert.equal(filterAgents(agents, { query: 'zzzz không có' }).length, 0);
});

test('category filter and grouping follow the registry category order', () => {
    const onlyOps = filterAgents(agents, { category: 'operations' });
    assert.ok(onlyOps.length > 0 && onlyOps.every((agent) => agent.category === 'operations'));
    const groups = groupByCategory(agents, definitions.categories);
    const order = definitions.categories.map((category) => category.id).filter((id) => groups.some((group) => group.id === id));
    assert.deepEqual(groups.map((group) => group.id), order);
});

test('partition hides unauthorized cards by default and separates setup cards', () => {
    const rows = [
        { ...agents[0], availability: { state: 'unauthorized', reason: '', missing: [] } },
        agents.find((agent) => agent.id === 'operations_monitor'),
        agents.find((agent) => agent.id === 'seo_assistant'),
    ];
    const noSite = partitionAgents(rows, null);
    assert.deepEqual(noSite.ready.map((agent) => agent.id), ['operations_monitor']);
    assert.deepEqual(noSite.blocked.map((agent) => agent.id), ['seo_assistant']);
    assert.equal(partitionAgents(rows, null, { includeUnauthorized: true }).blocked.length, 2);
    assert.deepEqual(partitionAgents(rows, 3).ready.map((agent) => agent.id), ['operations_monitor', 'seo_assistant']);
});

test('workflow links stay internal and carry the selected site', () => {
    assert.equal(workflowHref('/seo/keywords', 7), '/seo/keywords?site_id=7');
    assert.equal(workflowHref('/seo/articles?domain=x&tab=posts', 7), '/seo/articles?tab=posts&site_id=7');
    assert.equal(workflowHref('/seo/keywords', null), '/seo/keywords');
    assert.equal(workflowHref('https://evil.example/seo', 7), '#');
});

test('only analysis cards with tasks produce a chat preset', () => {
    assert.equal(chatPreset(agents.find((agent) => agent.id === 'article_writer')), null);
    const preset = chatPreset(agents.find((agent) => agent.id === 'seo_audit_analyst'));
    assert.equal(preset.id, 'seo_audit_analyst');
    assert.ok(preset.tasks.every((task) => task.prompt.length > 0));
    const modules = workspacePresetModules(preset);
    assert.equal(modules.length, 1);
    assert.ok(modules[0].questions.every((question) => question.system === true));
    assert.equal(workspacePresetModules(null), null);
});

test('scope helper builds the runtime site scope and falls back to global', () => {
    const sites = [{ id: 3, domain: 'a.test' }];
    assert.deepEqual(scopeForSite(sites, 3), { type: 'site', ref: 'site:3', siteId: 3, label: 'a.test' });
    assert.equal(scopeForSite(sites, 9).type, 'global');
});

test('host context keeps a valid agent hint only', () => {
    assert.deepEqual(normalizeHostContext({ appKey: 'seo-ops', agent: { id: 'seo_assistant', taskId: 'keywords' } }).agent, { id: 'seo_assistant', taskId: 'keywords' });
    assert.equal(normalizeHostContext({ appKey: 'seo-ops', agent: { id: 'Bad Id' } }).agent, undefined);
    assert.equal('agent' in normalizeHostContext({ appKey: 'seo-ops' }), false);
    assert.equal(normalizeAgentHint('seo_assistant'), null);
});

test('workspace threads are stored per principal, agent and website, never shared with the drawer', async () => {
    const { threadStorageKey } = await import('../widget/agentThreadState.js');
    const widget = readFileSync(new URL('../widget/AgentWidget.jsx', import.meta.url), 'utf8');
    assert.match(widget, /const threadStoreKey = agentPreset\?\.id \? `\$\{hostContext\.appKey\}:workspace:\$\{agentPreset\.id\}` : hostContext\.appKey;/);
    const key = (agent, scope, principal = '7') => threadStorageKey(agent ? `seo-ops:workspace:${agent}` : 'seo-ops', scope, principal);
    const keys = new Set([
        key('seo_audit_analyst', 'site:5'),
        key('seo_audit_analyst', 'site:6'),
        key('keyword_analyst', 'site:5'),
        key(null, 'site:5'),
        key('seo_audit_analyst', 'site:5', '8'),
    ]);
    assert.equal(keys.size, 5);
    assert.equal(key('seo_audit_analyst', 'site:5', ''), null);
});
