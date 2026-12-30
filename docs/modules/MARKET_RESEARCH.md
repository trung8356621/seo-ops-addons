# Market Research (Prepare Step 1.5)

Owner: `content-projects` (`src/Services/MarketResearch/`). Storage capability: `ai-prompt` `GoogleDriveStorage` (contract only).

```
1    Industry Context      (approved, per Owner cluster)
1.5  Market Research       ← this module
2    Website Direction     (reads the approved snapshot)
3    Master Strategy       (agentContext.market_research)
4    Keyword Foundation
     Planning              (Prepare gate + plan provenance)
```

## Scope

A research cluster = every website of one Owner bound to the same Industry Context key
(`seo_industry_context_key`). Research, versions and snapshots belong to `(owner_user_id, industry_context_key)`.
Another tenant's websites with the same key are never part of the cluster.

## Lifecycle

| Status | Meaning | Next |
|---|---|---|
| `awaiting_agent` | Inputs collected automatically; waiting for the Desktop agent | claim, submit, import, cancel |
| `researching` | Agent holds a lease (`lease_minutes`, default 90) | submit, import, cancel |
| `review` | Valid result stored, archived to Drive, compared with the current snapshot | approve, request-changes, reject, import |
| `approved` | Immutable snapshot created | — (refresh starts a new session) |
| `rejected`, `cancelled` | Terminal | start a new session |

One open session per cluster: `start` is idempotent. `refresh` starts a new session whose input carries the
previous approved snapshot; that snapshot stays current until the new one is approved.

The Owner does two things: start once and approve. Collection (Industry Context, website directions, GSC
metrics + top queries, Drive status), validation, normalization, comparison, Drive archiving and snapshot
creation are automatic.

## Evidence discipline

Each finding has `claim_type`:

| claim_type | Rule (enforced by `MarketResearchOutputValidator`) |
|---|---|
| `verified_fact` | ≥1 cited source with `retrieved_at`; non-internal sources need an http(s) URL |
| `inference` | cites sources or other findings (`section/key`) |
| `assumption` | allowed without evidence; shown as an assumption |
| `missing_evidence` | `missing.what` required (`capability` when a missing tool caused it) |

All ten sections are required (`market_demand, customer_segments, search_intent, competitors, products_pricing,
opportunities, seasonality, market_trends, content_gaps, business_implications`). Missing data is stated as `missing_evidence`,
never omitted. Source URL, publication date (`research_date`) and retrieval date are stored per source.

Internal sources created at start and citable for verified facts: `SYS-INDUSTRY`, `SYS-WEB-{site}`,
`SYS-GSC-{site}` (12-month Website Performance, only when GSC data exists) and `SYS-GSCQ-{site}` (query
intelligence). Imported data becomes `IMP-xxxxxxxx`.

External and internal evidence are kept apart. Every finding gets `evidence_basis`, one of `external`, `internal`,
`mixed`, `findings` or `none`. A market-level `verified_fact` (no `site_ids`) that rests only on internal sources
is rejected (`market_fact_internal_only`). Sources of type `web`, `serp` and `tool` must name a capability that was
verified for the session. The retrieval date cannot be after `research_date`. Publication dates older than the
section's `max_source_age_days` produce warnings.

## External research plan

`MarketResearchContract::OBJECTIVES` defines, for each section:

- research questions;
- whether external evidence is required;
- the maximum source age;
- an ordered fallback chain, for example `products_pricing`: `web_fetch` → `web_search` → `imported_research` →
  `missing_evidence`.

The agent input carries `research_plan`, with each fallback step marked `verified`, `needs_probe_or_unavailable` or
`always`, plus `evidence_scopes`. Every chain ends in `missing_evidence` or `assumption`, so no paid tool is ever
required.

## GSC intelligence

`MarketResearchGscIntelligence` builds 12 months of Website Performance from `seo_gsc_site_daily_performance`,
falling back to summed query rows. It gives:

- 28- and 90-day windows against the previous period;
- a monthly series and a seasonality index (6 or more complete months);
- a linear trend direction.

Query intelligence covers 90 days:

- distinct-query totals;
- a grouped pool of 2,000 queries with 28-day columns from one aggregate query;
- rising, declining, new and position 4–20 lists;
- a coverage block that states truncation.

The agent retrieves anything else on demand with the `gsc-queries` action (≤20 terms, ≤500 rows, 28/90/180/365
days). No list is capped at "top 50" as the only view.

## Optional capabilities

`web_search, web_fetch, serp_snapshot, keyword_volume_tool, competitor_traffic_tool, trend_tool,
imported_research, gsc, google_drive`. None is required.

A registered or declared tool is **not** treated as available. Agent tools become `verified` only through a
capability probe (`market-research.capability-probe.v1`) sent with `claim`, which needs evidence and must be less
than 24 hours old. Every claim resets them. `gsc`, `google_drive` and `imported_research` are verified by the
server.

Missing capabilities are listed in the input and in the result, and each one becomes an approval gap
(`capability:<name>`). Paid-tool data comes in through the Desktop `seo-data` dataset (`seo-data.dataset.v1`
envelope, `import` action). The backend does not run a second file parser.

## Approval (never implicit)

`approve` requires: status `review`; the caller's scope covers every website of the cluster; the cluster's
Industry Context core revision equals the one used at collection; every gap (`section/key` of each
`missing_evidence` finding and `capability:x` of each missing capability) acknowledged, either in
`acknowledge_gaps` or earlier through `acknowledge-gaps`. That action is a bulk acknowledgement for the
current attempt, bound to its `gaps_hash`, so a resubmission invalidates it.
Result: snapshot `vN` (`market-research.snapshot.v1`), sha256 `content_hash`, decision record, Drive archive.
The previous snapshot gets `superseded_at`/`superseded_by_snapshot_id` only; content and hash never change.

## Readiness and gates

`MarketResearchReadiness` implements `PlanningMarketResearchReadiness` (bound in `ContentProjectsServiceProvider`).
Per website: ready only when the cluster has a current snapshot that covers the website, matches the current
Industry Context revision and is younger than `max_age_days`. Reasons:
`market_research_industry_required, _required, _in_progress, _review_pending, _site_not_covered,
_stale_industry_context, _expired, _unavailable` (unreadable state fails closed).

Gate mode `SEO_MARKET_RESEARCH_GATE`:

| mode | Prepare gate step `market_research` | Blocks Planning |
|---|---|---|
| `advisory` (default) | evaluated, `ready` true/false shown | no |
| `enforce` | required | yes |
| `off` | `disabled`, ready null | no |

Not one mode reports PASS without an approved snapshot.

**Website Direction**: in `enforce`, Foundation `direction-confirm` saves the drafts first, then returns 423
`market_research_required` until the cluster has an approved snapshot. Draft editing is never blocked. `advisory`
confirms and returns warnings. Each confirmation and each Master Strategy activation records the snapshot it used
in `seo_market_research_links`.

If research is approved after the Direction was confirmed, the Prepare gate reports
`website_direction_predates_market_research`, which blocks in enforce mode and warns in advisory mode. Provenance
then lists `outdated_by_market_research` (Direction → Strategy → Keyword Foundation → Planning). Existing
staleness checks carry it down the chain. No record is deleted or rewritten. Gate provenance pins
`market_research_snapshot` per website; the Planning context step stores `market_research_snapshots`
(ref, version, content_hash) and the Planning export `03-market-research.json` lists them.

## Downstream consumers (compact snapshot `market-research.compact.v1`)

- Website Direction: `IndustryContextNativeService::directionContext()['market_research']`
- Master Strategy: `MasterStrategyService::agentContext()['market_research']`
- Planning agent: `PlanningAgentService::context()['market_research']`

Only approved snapshots are passed on, facts first, with `usage_rules` per claim type, plus `internal_evidence`
and `site_scope`.

`MarketResearchContract::consumerRules()` is added as `market_research_rules` to the Direction context and the
Master Strategy context, and Planning has it in its context and in `resources/prompts/planning-overview.v1.md`. A
`verified_fact` is cited, an `inference` is stated with its basis, an `assumption` is only a hypothesis, and
`missing_evidence` is named as unknown. When `available` is false, consumers must not invent research. The Desktop
builds the Direction and Strategy prompts and must pass these fields through (see the integration guide).

## Storage

Database (`omi_seo_ai`): `seo_market_research_sessions, _sources, _findings, _imports, _snapshots, _decisions,
_exports, _links, _notices`. `sessions.open_lock` is unique, so a cluster has one open session even under
concurrent starts; the loser reuses the winner's session. Migration `content-projects/database/migrations/2026_12_18_090000_create_seo_market_research_tables.php`
(additive only).

Google Drive (Owner's selected root, `SEO_MARKET_RESEARCH_DRIVE_ROOT`, default `SEO-OPS/Market Research`):

```
{root}/{industry-key}/sessions/{session_ref}/attempt-{n}/00-input.json 01-result.json 02-report.md 03-sources.json
{root}/{industry-key}/snapshots/v{NNN}-{snapshot_ref}/snapshot.json snapshot.md manifest.json
{root}/{industry-key}/index.json
```

`snapshot.json` is byte-identical to the stored content (sha256 = `content_hash`). Exports run in
`MarketResearchDriveExportJob` (queue `seo`); Drive unavailable → export `drive_unavailable`, workflow continues;
`market-research/export` re-queues pending archives.

## Notices and maintenance

`seo:market-research:maintain [--owner=]` is scheduled hourly at :17 (`withoutOverlapping`). It upserts deduped
notices, and retries pending Drive exports once Drive reports available (at most 12 attempts):

- `research_missing`, `review_pending`;
- `snapshot_expiring` (30 days before), `snapshot_expired`;
- `industry_context_changed`, `site_not_covered`;
- `direction_outdated`, `drive_export_pending`.

API: `notices`, `notice-dismiss`.

## Config

| Env | Default |
|---|---|
| `SEO_MARKET_RESEARCH_GATE` | `advisory` |
| `SEO_MARKET_RESEARCH_MAX_AGE_DAYS` | `180` (0 = no expiry) |
| `SEO_MARKET_RESEARCH_LEASE_MINUTES` | `90` |
| `SEO_MARKET_RESEARCH_DRIVE_ROOT` | `SEO-OPS/Market Research` |

API and Desktop integration: [MARKET_RESEARCH_DESKTOP_INTEGRATION.md](MARKET_RESEARCH_DESKTOP_INTEGRATION.md).
Complete example payloads: [market-research-payloads/](market-research-payloads/).

## Tests

All tests use synthetic fixtures (`tests/Fixtures/market-research/agent-output.valid.json`).

- `content-projects/tests/Unit/MarketResearchTest.php`: sqlite; registers the real addon provider through
  discovery, with no manual readiness binding.
- `content-projects/tests/Feature/MarketResearchDatabaseLaneTest.php`: reruns every case on a real engine and adds
  row-lock, cross-connection race and savepoint cases. It joins the existing lanes:

```
docker/lab/scripts/pg-lane.sh    --filter MarketResearchDatabaseLaneTest   # PostgreSQL 16, production engine
docker/lab/scripts/mysql-lane.sh --filter MarketResearchDatabaseLaneTest   # MySQL, optional
```

PostgreSQL is the default. Run the MySQL lane only to check compatibility between the two engines.

Without Docker, point `PG_LANE=1 PG_LANE_HOST=… PG_LANE_CORE_DB=…_test PG_LANE_SEO_DB=…_test` (or the
`MYSQL_LANE_*` equivalents) at any server with throwaway `_test` databases. Load
`database/pg-baseline/{mysql,omi_seo_ai}.sql` for PostgreSQL, and run PHP with `-d extension=pdo_pgsql`.
