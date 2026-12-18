# Market Research — Desktop agent integration guide

Backend contract for Prepare Step 1.5. This module does not change the Desktop agent; this guide lists what the
Desktop needs to integrate. Module overview: [MARKET_RESEARCH.md](MARKET_RESEARCH.md).

**Status (2026-12-18):** the backend is live on production in `advisory` mode (addons commit `e4bf65d9`). Contract
versions are frozen for Desktop integration:

| Contract | Version |
|---|---|
| API envelope | `market-research.api.v1` |
| Agent input | `market-research.agent-input.v1` |
| Agent output | `market-research.agent-output.v1` |
| Capability probe | `market-research.capability-probe.v1` |
| Dataset import | `seo-data.dataset.v1` (the Desktop dataset meta, unchanged) |
| Snapshot | `market-research.snapshot.v1` |
| Compact snapshot (consumers) | `market-research.compact.v1` |
| Readiness | `market-research-readiness.v1` |

A breaking change gets a new version string; fields may only be added inside a version.

### Desktop integration checklist

1. Prepare: add the step between Industry Context and Website Direction, driven by `overview.next_action` and `notices`.
2. Agent worker: `queue` → probe tools → `claim` with `capability_probe` → follow `research_plan` → `gsc-queries` when
   needed → `submit`; fix 422 issues with the same lease.
3. Review screen: sections by claim type and `evidence_basis`, sources with dates and capability, gaps,
   comparison. Then the bulk acknowledgement button (`acknowledge-gaps` with `gaps_hash`), then `approve`.
4. Datasets: a "Dùng làm bằng chứng Market Research" action on existing `seo-data` datasets → `import`.
5. Direction and Strategy prompts: pass `market_research` and `market_research_rules` from the backend context through
   `marketResearch`. Map or replace the local `MARKET_RESEARCH_RULES` with `consumer_rules`.
6. Handle 423 `market_research_required` on Direction confirm (enforce mode) by routing to the review screen.

**Complete example payloads**: [market-research-payloads/](market-research-payloads/). Each file holds the
request, the HTTP status and the full response of one step. They were produced by running the real backend flow on
synthetic fixtures; the `lease_token` values are masked.

| File | Step |
|---|---|
| `01-contract.json` | `contract`: schemas (input, output, probe, dataset), objectives, capabilities, consumer rules |
| `02-start.json` | Owner starts research (201) |
| `03-claim.json` | agent claim with `capability_probe`: lease plus full `market-research.agent-input.v1` |
| `04-gsc-queries.json` | targeted GSC query retrieval |
| `05-import.json` | import of a Desktop `seo-data` dataset |
| `06-submit-invalid.json` | 422 validation (unverified capability, unsourced facts) |
| `07-submit.json` | valid `market-research.agent-output.v1` submission |
| `08-session.json` | Owner review screen data (`actions.gaps_hash`) |
| `09-approve-missing-ack.json` | 422 `market_research_gaps_unacknowledged` |
| `10-acknowledge-gaps.json` | bulk acknowledgement of reviewed gaps |
| `11-approve.json` | approval, immutable snapshot |
| `12-status.json` | readiness per website |
| `13-snapshot-compact.json` | what Direction, Strategy and Planning receive |
| `14-notices.json` | refresh notices |
| `15-direction-gate.json` | Website Direction gate (enforce) |

## Endpoint

```
GET|POST /api/v1/external-agent/manager/workflows/market-research/{action}
Authorization: External Agent key of a Desktop Manager connection
```

GET actions take query parameters and POST actions take a JSON body. Every response has `"api": "market-research.api.v1"`.
Errors use the shape `{"api": "...", "error": {"code": "...", "message": "...", "details": {...}}}`.

| Action | Method | Input | Who |
|---|---|---|---|
| `contract` | GET | — | agent: schemas, rules, limits, objectives, capability catalog, `consumer_rules`, `gate_mode` |
| `overview` | GET | — | Owner UI: clusters, current snapshot, open session, `next_action` |
| `status` | GET | `site_id?` | readiness per website, plus `gate_mode` |
| `start` | POST | `site_id` or `industry_context_key`, `language?`, `market?`, `capabilities?[]`, `notes?` | Owner (201 new, 200 reused) |
| `refresh` | POST | same as start | Owner: new version from the current snapshot |
| `queue` | GET | — | agent: sessions to work on |
| `claim` | POST | `session_ref`, `agent?`, `capability_probe?[]` | agent: lease, verified capabilities, full input |
| `agent-input` | GET | `session_ref` | agent: input again, without a lease |
| `gsc-queries` | GET | `session_ref`, `site_id`, `terms?` (CSV, ≤20), `days?` 28\|90\|180\|365, `limit?` ≤500, `sort?` impressions\|clicks\|position | agent: targeted GSC retrieval |
| `import` | POST | `session_ref`, `contract: "seo-data.dataset.v1"`, `dataset{…}`, `rows[]` | Owner or agent |
| `submit` | POST | `session_ref`, `lease_token`, `output` | agent |
| `session` | GET | `session_ref` | Owner review screen |
| `acknowledge-gaps` | POST | `session_ref`, `gap_ids` (`"all"` or list), `gaps_hash`, `note?` | Owner: bulk acknowledgement |
| `approve` | POST | `session_ref`, `acknowledge_gaps?[]`, `note?` | Owner |
| `request-changes` | POST | `session_ref`, `note` | Owner: sends it back to the agent |
| `reject` / `cancel` | POST | `session_ref`, `note?` | Owner |
| `history` | GET | `site_id` or `industry_context_key` | versions |
| `snapshot` | GET | `snapshot_ref` or `site_id`, `format` full\|compact | consumers |
| `compare` | GET | `target_ref`, `base_ref?` (mrs_… or mr_…) | Owner |
| `export-preview` | GET | `session_ref` or `snapshot_ref` | Markdown/JSON files inline |
| `export` | POST | — | re-queue Drive archives (automatic after reconnect; manual fallback) |
| `notices` | GET | `status?` open\|all | Owner: refresh notices |
| `notice-dismiss` | POST | `notice_id` | Owner |

Error codes worth handling:

| Code | HTTP | Desktop behaviour |
|---|---|---|
| `market_research_cluster_required`, `industry_context_required` | 423 | send the Owner to Industry Context |
| `market_research_leased`, `market_research_lease_mismatch` | 409 | another agent holds the session; claim again later |
| `market_research_output_invalid` | 422 | fix `details.validation.issues[]` (`path/code/message`) and submit again with the same lease |
| `market_research_gaps_unacknowledged` | 422 | show `details.unacknowledged_gaps` to the Owner |
| `market_research_gaps_changed` | 409 | gaps changed after review (new attempt): reload `session` |
| `market_research_gap_unknown` | 422 | stale gap id: reload `session` |
| `market_research_input_stale` | 409 | Industry Context changed: `refresh` |
| `market_research_not_accepting` | 409 | `gsc-queries` only works while a session is open |
| `site_required` | 422 | `gsc-queries` needs a `site_id` from the session cluster |
| `market_research_scope_incomplete`, `external_agent_site_scope_denied` | 403 | the connection does not cover the cluster |
| `market_research_unavailable` | 503 | not migrated yet |
| `market_research_required` (Foundation workflow, Website Direction confirm) | 423 | enforce mode: approve research first (see Direction gate) |

## Capability requirements

Market research must not assume that a registered tool works. The backend tracks each capability's status for
every session:

| Capability | Label | Verified by | Desktop catalog mapping | Used for |
|---|---|---|---|---|
| `web_search` | Tìm kiếm web | agent probe | — (model or provider tool) | market reports, competitors, trends |
| `web_fetch` | Đọc trang web | agent probe | — (model or provider tool) | competitor product and price pages |
| `serp_snapshot` | Ảnh chụp SERP | agent probe | `serp.analysis` | intent, SERP competitors |
| `keyword_volume_tool` | Công cụ volume từ khóa | agent probe | `keyword.volume`, `keyword.research` | market demand outside the site |
| `competitor_traffic_tool` | Công cụ traffic đối thủ | agent probe | `competitor.discovery` | competitor size and share |
| `trend_tool` | Xu hướng tìm kiếm | agent probe | — | seasonality and trend outside the site |
| `imported_research` | Dữ liệu nhập | server | Desktop `seo-data` datasets | any section the dataset covers |
| `gsc` | Google Search Console | server | `search.performance` | internal: the website's own share of demand |
| `google_drive` | Google Drive | server | — | archives only, never evidence |

`tool_id` in a probe is free text: the catalog id or provider tool name the agent actually called. The
catalog mapping column comes from `MarketResearchContract::CAPABILITIES[*].desktop`.

Statuses: `verified`, `declared` (sent by `start`, not yet tested), `unverified`, `unavailable`, `failed`,
`untested`. **Only `verified` capabilities can back a source.**

### Capability probe (`market-research.capability-probe.v1`)

Before researching, the agent makes one cheap real call per tool, such as one search query or one SERP fetch. It
sends the result with `claim`:

```json
POST .../market-research/claim
{
  "session_ref": "mr_01ma426efybazcd6apkxf6pr4g",
  "agent": "desktop-agent/1.4",
  "capability_probe": [
    {"capability": "web_search", "status": "verified", "checked_at": "2026-12-18T14:52:19+07:00", "tool_id": "web.search", "evidence": "test query returned 10 results"},
    {"capability": "web_fetch", "status": "verified", "checked_at": "2026-12-18T14:52:19+07:00", "tool_id": "web.fetch", "evidence": "fetched https://example.org (200)"},
    {"capability": "serp_snapshot", "status": "verified", "checked_at": "2026-12-18T14:52:19+07:00", "tool_id": "serp.snapshot", "evidence": "SERP for test query captured"},
    {"capability": "trend_tool", "status": "verified", "checked_at": "2026-12-18T14:52:19+07:00", "tool_id": "trends.explore", "evidence": "12-month series returned"},
    {"capability": "keyword_volume_tool", "status": "unavailable", "checked_at": "2026-12-18T14:52:19+07:00", "limitations": ["no paid API key configured"]},
    {"capability": "competitor_traffic_tool", "status": "failed", "checked_at": "2026-12-18T14:52:19+07:00", "limitations": ["HTTP 401 from provider"]}
  ]
}
```

Rules enforced by the server (`probe_issues[]` in the claim response):

- A `verified` probe needs `checked_at` within the last 24 hours (`probe_stale`) and non-empty `evidence`
  (`probe_evidence_required`). Otherwise the capability stays `untested`.
- `gsc`, `google_drive` and `imported_research` are server-verified. A probe for them is ignored
  (`capability_server_verified`).
- Every claim resets the agent capabilities, so a new agent or a re-claim must probe again.
- `evidence` and `limitations` must never contain credentials.

The claim response returns `capabilities.statuses` and `capabilities.verified` (see `03-claim.json`).

## External research plan

`input.input.research_plan` (in `03-claim.json`) gives the agent one entry per section. Each entry has:

- `questions`: research objectives.
- `evidence`: `external_required`, `max_source_age_days`, and the fields to record per source (`url`,
  `published_at`, `retrieved_at`, `market`, `capability`).
- `fallback`: an ordered chain whose steps carry a status, `verified`, `needs_probe_or_unavailable` or `always`.

The agent uses the first `verified` step and falls back down the chain. The last step is always
`missing_evidence` or `assumption`, so a missing paid tool never blocks the session. Example chain for
`products_pricing`: `web_fetch` → `web_search` → `imported_research` → `missing_evidence`.

`input.input.evidence_scopes` separates the two kinds of evidence:

- **external**: sources of type `web`, `serp`, `tool` and imports. They describe the market.
- **internal**: sources of type `gsc`, `website` and `industry_context`. They describe only this website.

### Source provenance (enforced by the validator)

- Sources of type `web`, `serp` and `tool` must name the `capability` that produced them, and that capability must
  be verified for the session. Issues: `source_capability_required`, `capability_not_verified`.
- `retrieved_at` cannot be after `research_date` (`retrieved_after_research_date`). A retrieval more than 30 days
  older than `research_date` gives the warning `retrieval_old`.
- `published_at` older than the section's `max_source_age_days` gives the warning `source_outdated`.
- `capabilities_used` may only list verified capabilities.
- Each finding gets `evidence_basis`: `external`, `internal`, `mixed`, `findings` or `none`.
- A market-level `verified_fact` (no `site_ids`) backed only by internal sources is rejected
  (`market_fact_internal_only`). GSC proves what *this website* receives, not what the market demands.

## GSC intelligence

`input.input.sites[].gsc` (shape in `03-claim.json`) is built with bounded aggregation, so it does not depend on a
"top 50 queries" list:

- `performance`: 12 months of Website Performance (`seo_gsc_site_daily_performance`). Includes 28- and 90-day
  windows against the previous period, a monthly series, a seasonality index with peak and low months (when there
  are at least 6 complete months), a linear trend direction, and `days_with_data`. When the site table is empty it
  falls back to summed query rows (`source: "query_rows_sum"`).
- `queries`: 90 days of query rows. `COUNT(DISTINCT query)` totals, a grouped pool of up to 2,000 queries, and
  derived lists (top impressions or clicks, rising, declining, new in the last 28 days, positions 4–20). Also a
  `coverage` block (`pool_truncated`, `pool_impressions_share`) and Vietnamese `limitations`.
- `input.input.gsc_window`: the date window. The data lag follows the Planning GSC coverage.

For anything outside the pool, the agent calls `gsc-queries`:

```
GET .../market-research/gsc-queries?session_ref=mr_…&site_id=9101&terms=balo%20h%E1%BB%8Dc%20sinh,balo%20laptop&days=365&limit=200&sort=impressions
```

Matching is case-insensitive substring (`LOWER(query) LIKE`), on both PostgreSQL and MySQL. Results are aggregated per
query and cite source `SYS-GSCQ-{site_id}` (see `04-gsc-queries.json`).

## Imported data: one import system

The backend does **not** parse files. The Desktop `seo-data` service (tool catalog `import.<vendor>`) already
detects the vendor, maps columns, normalises rows, checks freshness and dedupes by file hash. Market Research only
accepts the result as a `seo-data.dataset.v1` envelope:

```json
POST .../market-research/import
{
  "session_ref": "mr_01ma426efybazcd6apkxf6pr4g",
  "contract": "seo-data.dataset.v1",
  "dataset": { "...": "the Desktop dataset meta object, unchanged (service.js import meta)" },
  "rows": [ "... normalised rows from SeoDataService.rows(id), at most 5,000 ..." ]
}
```

The complete request and response are in `05-import.json`. Field mapping:

| Desktop meta field | Backend use |
|---|---|
| `id`, `file_hash` | dedupe (a second import of the same dataset returns `duplicate: true`) |
| `vendor`, `vendor_name`, `tool_id` | must be one of the nine Desktop vendors; `tool_id` defaults to `import.<vendor>` |
| `dataset_type` | maps to research capabilities: `keywords` or `organic_positions` → `keyword_volume_tool`; `competitors` → `competitor_traffic_tool`; `serp` → `serp_snapshot` |
| `mode`, `status` | must be `snapshot` and one of `active`, `imported`, `ready` |
| `subject` | `own`, `competitor` or `market` (`market` is accepted for cross-site research files) |
| `collected_at` | required and not in the future; becomes the source `published_at` and `research_date` |
| `site_id` | must belong to the cluster, or be null |
| `rows` (count), `warnings`, `capabilities`, `note` | stored as metadata; `row_count` keeps the full Desktop count |
| `market` | optional (not set by Desktop today) |

The response returns `source_ref` (`IMP-…`), which the agent cites in `evidence_refs`. An import also marks
`imported_research` as available for the session. Desktop should offer "Dùng làm bằng chứng Market Research" on an
existing dataset instead of a second upload screen.

## Recommended Desktop flow

1. Prepare screen → `overview`. `next_action` is one of `start`, `wait_agent`, `review` or `refresh_optional`.
   Show `notices` (refresh, Drive, outdated Direction) on the same screen.
2. The Owner clicks **Bắt đầu nghiên cứu** → `start` with the tools this Desktop has (`capabilities`). The Owner is
   not asked anything else.
3. Agent loop:
   1. `queue` → `claim` with `capability_probe`.
   2. Follow `research_plan` using only verified capabilities, plus `gsc-queries` as needed.
   3. `submit`. On 422, fix the listed issues and submit again with the same lease. When the lease expires, `claim`
      again (and probe again).
4. Owner review: `session` shows sections by claim type and `evidence_basis`, sources (URL, publish and retrieval
   dates, capability), `gaps`, and the comparison with the current snapshot. If the Owner has paid-tool datasets,
   `import` them and `request-changes` so the agent cites them.
5. Gaps: the Owner reviews the list, then clicks **Xác nhận đã xem tất cả** → `acknowledge-gaps` with
   `gap_ids: "all"` and the `gaps_hash` from the screen they saw. The hash binds the acknowledgement to that
   attempt. If the agent submits again, the hash changes and the call returns 409. **Never send it automatically.**
6. **Duyệt** → `approve`. `acknowledge_gaps` can stay empty once the gaps are acknowledged.
7. Website Direction, Master Strategy and Planning read the approved snapshot themselves. The Desktop does not copy
   it.

## Website Direction gate

`gate_mode` (`seo-content-ai.market_research.gate`): `off`, `advisory` (default) or `enforce`.

- **enforce**: Foundation `direction-confirm` first saves the drafts, then refuses confirmation with **423
  `market_research_required`** until every site in the cluster has an approved snapshot. Draft editing always works.
- **advisory**: confirmation succeeds and the response includes `market_research.warnings`.
- After confirmation, the response includes `market_research.snapshot_ref`, and a link
  (`seo_market_research_links`) records which snapshot each Direction confirmation used.

When research is approved *after* the Direction was confirmed, the Planning gate reports
`website_direction_predates_market_research`. In enforce mode it blocks; in advisory mode it warns. Provenance
reports `outdated_by_market_research = [website_direction, master_strategy, keyword_foundation, planning]`, and a
`direction_outdated` notice appears. Nothing is deleted: the Owner reconfirms the Direction, and Strategy, Keyword
Foundation and Planning follow their existing staleness chain.

## Consumer rules (prompts)

`contract.consumer_rules` and every compact snapshot (`13-snapshot-compact.json`, `usage_rules`) say how to use
findings:

- `verified_fact` may be stated as fact and cited (`facts.market_research.<section>/<key>`).
- `inference` must be phrased as a conclusion with its basis.
- `assumption` is a hypothesis to test, never a basis for targets.
- `missing_evidence` must be named as unknown; it is never filled in.
- `evidence_basis: internal` describes this website only, not the market.
- `site_ids` limits a finding to those websites.
- `available: false` means no approved research: say so, do not invent it.

The backend puts these into the Direction context (`market_research_rules`), the Master Strategy agent context and
the Planning prompt (`planning-overview.v1.md`).

**Desktop gap:** Desktop builds the Direction and Strategy prompts itself.

- `compactDirectionContext()` drops unknown top-level fields, so `market_research` and `market_research_rules`
  reach the prompt only if Desktop passes them through its `marketResearch` parameter.
- Desktop's own `MARKET_RESEARCH_RULES` uses a different vocabulary (observed evidence, vendor claims, hypotheses,
  unknowns). Map it to the four claim types above, or replace it with `consumer_rules` from the API.

## Notices and automation

The `seo:market-research:maintain` command runs hourly (`hourlyAt(17)`, `withoutOverlapping`) and upserts deduped
notices per Owner cluster:

| Kind | When |
|---|---|
| `research_missing` | a cluster with confirmed Industry Context has no snapshot |
| `review_pending` | submitted more than 3 days ago and not reviewed |
| `snapshot_expiring` | less than 30 days before the snapshot expires (180 days) |
| `snapshot_expired` | the snapshot has expired |
| `industry_context_changed` | the snapshot was built on an older Industry Context revision |
| `site_not_covered` | a site joined the cluster after approval |
| `direction_outdated` | the Direction was confirmed before the current research |
| `drive_export_pending` | Drive archives are waiting |

There is no "Drive connected" event, so the same command retries pending, failed or `drive_unavailable` exports as
soon as Drive reports available (12 attempts at most). It resolves the notice when nothing is pending. A dismissed
notice stays dismissed until its condition changes. A resolved notice reopens if the problem comes back.

## Planning gate payload

`planning` readiness (`planning-prepare-gate.v1`) contains a `market_research` step:

```json
{"key": "market_research", "label": "Market Research (Step 1.5)", "required": false, "mode": "advisory",
 "status": "advisory", "ready": false, "ready_count": 1, "total": 2, "blocked_site_ids": [9104],
 "cta": {"view": "prepare", "step": "market-research"}}
```

With `enforce`, `required` is `true`, the step blocks Planning, and it appears in `next_step`. `status` is one of
`required`, `advisory`, `disabled` or `not_implemented`. Desktop should show the step in Prepare between Industry
Context and Website Direction, and route the `market-research` CTA to the review screen.
