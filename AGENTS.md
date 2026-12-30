# omnichannel-addons

Peer-addon monorepo — **one Git repo**, many peer folders. No parent/child hierarchy.

## Peers
search-foundation · seo · search-intelligence · ai-prompt · content · content-projects · media · wordpress · publishing · site-sync · agent (legacy) · agent-runtime · social · social-automation · commerce · seeding · seo-content-ai-compat

## Rules
1. Addon cannot add business columns to another addon's table.
2. Cross-addon: capability / command / event / stable DTO only.
3. No sibling implementation imports.
4. `seo-content-ai-compat` = Filament views/lang/panel bootstrap only — no new business.

## Mandatory execution skills

For all coding, editing, debugging, testing, and implementation tasks, always apply:

- `seo-ops-execution-guard`
- `seo-ops-token-discipline`
- `compact-coding`

`seo-ops-execution-guard` controls when to stop, change strategy, or ask the user.
`seo-ops-token-discipline` controls context loading, tool-call volume, discovery, and verification cost.
`compact-coding` requires deep execution, proper verification, and minimal reporting.

These skills are mandatory unless the user explicitly overrides them.

## Feature → owner
| Feature | Folder |
|---------|--------|
| Article / editor | `content/` |
| Featured / gallery | `media/` |
| SEO score/audit | `seo/` |
| Performance Hub | `search-intelligence/` |
| **Topic Core (site-scoped)** | `search-intelligence/` — see `docs/modules/TOPIC_CORE.md` |
| WP sync | `wordpress/` |
| Publishing | `publishing/` |
| Content Project | `content-projects/` |
| **Content Project architecture (domain ownership)** | `docs/modules/CONTENT_PROJECT_ARCHITECTURE.md` — Project is domain-neutral; **item/task.site_id** is canonical site ownership |
| AI/prompt | `ai-prompt/` |
| Site Sync | `site-sync/` |
| Agent Workspace (legacy, reference-only) | `agent/` |
| **Agent Runtime** (routing, Skill retrieval, typed data; server chat retired D-45) | `agent-runtime/` — see `agent-runtime/README.md` |
| **External Agent / MCP** capabilities | `agent-runtime/src/ExternalAgent`, `ai-prompt/src/Services/ExternalAgent` |
| Content Project MCP HTTP `/api/v1/agent/mcp/*` | `content-projects/routes/api-v1.php` |
| **Keyword Foundation** (Survey ledger, Canonical Tags, Topic scope, Native Manager API) | `content-projects/src/Services/Foundation/` |
| Social Profile / manual share | `social/` |
| **Social Automation** (RPA control plane, global) | `social-automation/` |
| Seeding Topic V2 / Link Intelligence | `seeding/` |
| **Site Link Policy** (consumer composition) | `search-foundation/` — see `docs/modules/SITE_LINK_POLICY.md` |
| **Industry Group** (Match & Research read model) | `search-foundation/` — see `docs/modules/INDUSTRY_GROUP.md` |

## Website type (Manufacturer ≠ production)

UI label **Manufacturer** persists as internal key **`production`**. Ecommerce persists as **`e-commerce`**.  
Canonical doc: `docs/modules/WEBSITE_TYPE.md`. Do not rename `production` casually; do not treat `production` as a UI label.

## Site links (do not conflate)

| Concept | Meaning |
|---------|---------|
| Domain Link List | Curated `seo_domain_prompt_context.links` |
| Site Sync Link Catalog | `effectiveLinks()` = WP ∪ Manual − Excluded |
| Site Link Policy | Read-only composition for Keyword / Editor (`SiteLinkPolicyResolver`) |

Canonical: `docs/modules/SITE_LINK_POLICY.md`. Topic seeds = curated Domain Link List + all-depth product_cat (not Site Sync catalog).

## Seeding AI vs shared AI stack

Seeding Gen Comment **owns** MCP context, Flexible Seeding UI state, and Seeding debug history.

It **must use** the shared ai-prompt Interactive executor + Routing Policy (`quick_free` default) — not a Seeding-local provider/HTTP/routing planner.

Do **not**:
- call OpenRouter/Gemini/DeepSeek from Seeding
- duplicate `AiCandidatePlanner` / health / cooldown in Seeding
- hold DB transactions open during provider calls

Shared Prompt binding (`seeding.comment.generate`) + AI History (Prompt Result / routing attempts) are intentional.
Seeding-local duplication is preferred only for Seeding domain concerns (MCP, seed batches, reports), not for AI routing.

## EDITOR WIDGET LOCKS

**SEO remains unlocked for active development.** All other registered Article Editor widgets are locked (manifest-driven; guard does not hard-code IDs).

Typical locked ids include: `featured`, `images`, `gallery`, `reviews`, `links`, `cta`, `vocabulary`, `faq`, `ai-chat`, `publishing`, `status`.

Before editing Editor code, check the widget lock manifest:
`content/editor-widget-locks.json`

Commands (from `omnichannel-client`):

- `npm run check:editor-widget-locks`
- `npm run widget-lock -- status`
- `npm run widget-lock -- unlock <id>`
- `npm run widget-lock -- lock <id>`

Do not refactor, rename, localize, clean up, or indirectly modify
locked widget behavior.

`status` currently displays **Trạng thái**.
Its missing locale is known and intentionally frozen.

Manifest = policy. Guard = generic enforcement. Never hard-code widget IDs in the guard.

## Test policy (Owner decision, 2026-12-30)

- PostgreSQL is the default test database. Run MySQL only when compatibility between the two engines is itself in question; otherwise do not start it. Keep MySQL support and the existing MySQL tests.
- Run the focused tests for what the change affects, not the full regression after each fix.
- Work in this checkout. No clone, worktree, temporary source copy, Docker or new environment is required.
- Rules that protect production, data, permissions and secrets are unchanged. Commands and setup: `../AGENTS.md`.

## VPS-First Workflow
- Read and edit code locally in this addons repo and sibling `../client`.
- Audit runtime and accept UI directly on the VPS (`https://seo-ops.duckdns.org`) via SSH (`ssh seo-ops`).
- Prioritize `D:\Projects\seo-ops-sync` for deployment (read `D:\Projects\seo-ops-sync\README.md` first; never modify `seo-ops-sync` source).
- Do NOT start local Laravel dev servers, Docker Desktop, or create new test/demo environments, and do NOT ask the owner to log in manually in a browser to assist testing. Use SSH and authenticated HTTP kernel smoke tests.
