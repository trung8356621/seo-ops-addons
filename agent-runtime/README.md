# Agent Runtime

Backend for Agent routing, Skill retrieval, typed business data and the External Agent (MCP) data services. The
server-side chat runtime (Answer Runtime → AgentResponse → React renderer) was retired (D-45): conversations run in the
Native Manager Desktop (`desktop-agent`), which calls these capabilities.

`addons/agent` stays **LEGACY / REFERENCE-ONLY**. This addon must not import `Omnichannel\Addons\Agent\...` and must
not recreate `seo_agent_*` tables.

## Where things are

| Area | Folder |
|------|--------|
| Routing / Skill catalog / retrieval | `src/Routing`, `src/Catalog`, `src/Retrieval`, `src/StructuredRag` |
| Typed business data (handlers) | `src/Business` |
| External Agent data + SEO analysis | `src/ExternalAgent` (prompt MCP: `ai-prompt/src/Services/ExternalAgent`) |
| Decision model source | `ai-prompt/src/Contracts/DecisionModelSource.php` |
| SEO Access | `src/Access` |

## Project scope

| UI | Scope |
|----|--------|
| All Sites | `{ "type": "global" }` |
| One site | `{ "type": "site", "site_id": 7, "site_ref": "site:7" }` |

Global is not `site_id = 0` and not a null site.

## SEO Access

Site reads use the HTTP contract `POST /api/v1/services/seo/access` (server-only bearer) then
`GET /api/v1/access/{token}/site|keywords|gsc`. The bearer comes from `AGENT_RUNTIME_SEO_ACCESS_BEARER`
(`config/agent-runtime.php`); it is never stored in `service_api_credentials` and never enters model input.
