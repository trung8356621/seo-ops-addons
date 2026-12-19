# API Capability and Evidence (shared)

Status: implemented on branch `feature/api-capability-evidence` (addons), based on `d4ead7f5`. Not deployed.
Design source: *SEO-OPS — API Capability Discovery* checkpoint, 19/12/2026 (Owner decisions §2–§6).

One layer for the whole SEO-OPS product. It answers three questions:

1. **What can each API Connection do?** Capability tags, persisted, with a state: declared, discovered, verified, failed. "Stale" and "unknown" are computed when the tags are read.
2. **What evidence do we already have?** Normalized provider responses stored on the server, with provenance and freshness. Every Desktop client of the owner shares them.
3. **What has it cost?** A quota ledger and a guard that refuses a run before any request is made.

Market Research is the first consumer. It reuses the existing API Connections, credentials and adapters (`SerpApiProvider`) and the Market Research capability taxonomy. There is no second API management system and no Core change.

## 1. Storage (`omi_seo_ai`, owner: search-intelligence)

Migration `search-intelligence/database/migrations/2026_12_19_160000_create_seo_api_capability_evidence_tables.php`. Additive only: three new tables, nothing else changes.

| Table | Key | Purpose |
|---|---|---|
| `seo_api_capabilities` | unique (owner, connection_ref, capability, operation) | Capability tags. `connection_ref` is the API Connections row id (`serp:1`, `dfs:2`, `ext:3`, `gsc:4`). A `__discovery__` row records each agent discovery pass. |
| `seo_api_evidence` | unique `ref`; unique (owner_user_id, provider, provider_request_id) | Immutable evidence payloads. `fingerprint` identifies the request so it can be reused; `fresh_until` sets how long it can be reused. |
| `seo_api_quota_ledger` | — | One row per live request (`used` / `failed`) and per guard refusal (`refused`, 0 requests). |

No table stores a key. A payload that contains `api_key=…` is refused. Every error text that can leave the backend or reach a log, ledger note or capability `last_error` goes through `ApiEvidenceRedactor`: the connection's own key (literal and URL-encoded) and `api_key=`/`token=`/`Authorization:`/JSON key patterns become `[redacted]`. Exceptions thrown while fetching (timeouts, connection errors whose message holds the request URL) are caught, redacted and recorded as a transient failure.

**Owner isolation.** Evidence, capability tags and the quota ledger are all keyed by owner. Reuse, `get`, `list`, `aggregate` (even with explicit refs) and the daily cap never cross owners. SerpApi may serve the same cached search id to two accounts; each owner then gets its own row, and if both refs would collide in the same second the second owner's ref is salted with its owner id. Recovering a record whose ref another owner already holds is refused with `evidence_ref_conflict` (409), never merged.

Production migration (single file, core ledger, as for other addons. Never `seo-ops:pg-migrate`):

```
sudo -u www-data php artisan migrate --path=../seo-ops-addons/search-intelligence/database/migrations/2026_12_19_160000_create_seo_api_capability_evidence_tables.php --force
```

The migration calls `Schema::connection('omi_seo_ai')` directly. **Do not** use `--pretend`: pretend only covers the default connection, so the DDL would actually run.

## 2. Capability states

| State | Set by | Meaning |
|---|---|---|
| declared | adapter catalog (`ApiCapabilityCatalog`), synced lazily | The adapter is built to call it. Nothing has been proven for the Owner's plan or key. |
| discovered | agent proposal (`capability-propose`) | Proposed from documentation or metadata. It never upgrades itself to verified. |
| verified | a contract-checked request succeeded (Quick Audit, or recovery of a past successful one) | Carries `evidence_ref` and `verified_at`. |
| failed | non-transient error (auth, plan, malformed/contract) | `last_error` is kept. An agent proposal cannot override it. |
| stale (read-time) | verified more than 30 days ago | Re-check before relying on it. |
| unknown (read-time) | the connection status could not be read | Never means "capability absent". |

Transient errors (429, 5xx, timeout, provider quota exhausted) update only `last_error` and `checked_at`. They never unverify a capability.
A capability tag says nothing about access rights, and a verified tool does not mean a finding has enough evidence. Consumers still check scope, freshness and source.

### SerpApi declarations

| Capability | Operation | Requests | Note |
|---|---|---|---|
| serp_snapshot | `google` | 1 | Verified on production by the 19/12 Quick Audit (`SERP-5d40e9a9`). |
| trend_tool | `google_trends:TIMESERIES` | 1 | Relative interest 0–100, **not volume**. Not tested on the current plan. |
| trend_tool | `google_trends:RELATED_QUERIES` | 1 | Top/rising related queries. Not tested on the current plan. |
| keyword_ideas | `google_autocomplete` | 1 | Suggestions, no volume. Not tested on the current plan. |
| keyword_ideas | `derived:serp_related` | 0 | Related searches and People Also Ask from stored SERP evidence. |
| competitor_discovery | `derived:serp_domains` | 0 | Organic domains from stored SERP evidence. This is not traffic. |

SerpApi never declares `keyword_volume_tool` or `competitor_traffic_tool`. The indirect capabilities (`keyword_ideas`, `competitor_discovery`) are new taxonomy keys. They have no `market_research` mapping, so they cannot satisfy a Market Research finding that needs volume or traffic.

The existing `SeoProviderDefinition` capability matrix (rank tracking, Performance Hub) is unchanged. It describes what the dashboard implements. This layer describes what each Owner's connection has been shown to do.

## 3. Request discipline (every live operation)

1. Deduplicate the requested items (at most 3 per call).
2. **Reuse** fresh stored evidence with the same fingerprint (`provider | operation | normalized q, gl, hl, location, device, num, data_type, geo, date, cat, gprop, tz, client`; the query and location are lower-cased and spaces are collapsed). The operation carries the engine (`google`, `google_trends:TIMESERIES`, `google_autocomplete`, …), and `date` is the Trends measurement period, so a different location, device, market, language, depth, engine, data type or period is always a new request. This costs 0 requests, and every Desktop client of the owner sees it.
3. **Quota guard** for the remaining items only: the daily cap per provider (config `search-intelligence.api_evidence.daily_requests`, default 30) and the provider's remaining credits (from the free account endpoint). On refusal it throws `api_quota_exceeded` (HTTP 429) before any request and writes a `refused` ledger row.
4. Take the owner+provider lock (TTL 180 s; waits up to `search-intelligence.api_evidence.lock_wait_seconds`, default 20; then `conflict` 409). The lock lives in a cache store shared by every HTTP worker: `search-intelligence.api_evidence.lock_store` (null = default cache store). Redis, database (`cache_locks`), memcached and dynamodb work across workers and hosts; file works across php-fpm workers on one host. An `array` store (per process) is refused outside unit tests with `lock_store_unsafe` (503) before any request. **Inside the lock, steps 2–3 run again**: a concurrent client that just stored the same evidence is reused (also with `force_refresh`, when the stored ref is newer than the one seen before waiting), and the quota guard counts usage recorded by the other run, so concurrent runs can neither duplicate a request nor exceed the cap together. Then one request per remaining item.
5. Persist the evidence (ref, provenance, `fresh_until`), a ledger row, and the capability check.

`dry_run` runs steps 1–3 and returns the plan: `requests` = live requests needed, `reuse[]`, `budget.allowed`, credits.
`force_refresh` skips step 2 for evidence that existed before the call. It still goes through the guard. If the provider returns a search id the owner already stored (provider-side cache), the stored row is cited instead of a duplicate.

Freshness: SERP 7 days, Trends 7 days, Autocomplete 30 days. Recovered evidence counts from its original `retrieved_at`.

## 4. Evidence refs

`<PREFIX>-` + the first 8 hex characters of `sha256("<search_id>|<query>|<retrieved_at>")`. This is the formula Desktop already uses (`review.js serpRef`), so a ref is identical on every client. Prefixes: `SERP` (Google SERP), `TRD` (Trends), `KWI` (Autocomplete).
The server returns `ref` and `retrieved_at` inside every evidence object. **Desktop should store the server `ref` instead of recomputing it.**

## 5. Native Manager API

### Market Research (existing actions, backward compatible)

`/api/v1/external-agent/manager/workflows/market-research/…`

- `GET tools`: unchanged fields. Each row also has `capability_tags[]` (`capability, operation, state, source, verified_at, evidence_ref, last_error`). `capabilities` (MR keys) is unchanged.
- `POST serp-quick-audit`: same input and same fields. New fields:
  - `plan.requests` is now the number of live requests after reuse. `plan.reuse[]`, `plan.connection_ref`, `plan.budget`.
  - Result: `reused`, `refs[]`.
  - Per result: `ref`, `reused`. `evidence.ref`, `evidence.retrieved_at`, `evidence.fresh_until`.
  - Optional input `force_refresh`.
  - New error `api_quota_exceeded` (429) with `details.reason` (`daily_cap` / `provider_credits`).

  The session ref is recorded as `consumer_ref` on the evidence and the ledger.

### Shared layer (new workflow `api-evidence`)

`/api/v1/external-agent/manager/workflows/api-evidence/{action}`. Body `api = api-evidence.api.v1`, errors `{error: {code, message, details?}}`. The owner is the Desktop connection's account owner.

| Action | Method | Input | Output |
|---|---|---|---|
| `capabilities` | GET | — | connections, each with `capabilities[]` and `discovery` status; taxonomy; states |
| `discovery-task` | GET | `connection_ref` | the fixed discovery task: declared ops, documentation URLs, taxonomy, proposal schema, rules, `status.due` |
| `capability-propose` | POST | `connection_ref, agent, proposals[{capability, operation, reason, doc_url?}], summary?` | `accepted[]`, `rejected[]` (codes), `discovery` record |
| `evidence` | GET | `ref` **or** filters `capability, provider, query, refs, fresh_only, limit, with_payload` | one evidence (with payload) or a list (light unless `with_payload`) |
| `aggregate` | GET | `refs?` (comma list), `limit?` | `competitor_domains[]`, `keyword_ideas[]` from stored evidence; `requests_used: 0` |
| `quota` | GET | `provider?`, `days?` | per provider used / failed / refused, daily cap, used today; last 20 rows |
| `serp` | POST | as `serp-quick-audit` (`queries[]`, `gl, hl, device, location, num, dry_run, force_refresh, consumer, consumer_ref`) | same envelope as Quick Audit |
| `engine` | POST | `operation` (`google_trends:TIMESERIES` / `google_trends:RELATED_QUERIES` / `google_autocomplete`), `queries[]`, `geo?, date?, gl?, hl?, dry_run?, force_refresh?` | same envelope; Trends/Autocomplete payloads |
| `recover` | POST | `records[]` (Desktop SERP evidence objects), `connection_ref?`, `dry_run?`, `source_label?` | per record `ok`, `issues[]` or `duplicate/conflict/fresh_until`; `requests_used: 0` |

## 6. Agent-assisted discovery (lightweight, stored)

- Trigger: `discovery-task.status.due` is true when discovery has never run, ran more than 30 days ago, or the connection was updated after the last pass.
- The agent reads only public documentation. It makes no API call and spends no quota. It then posts **once** to `capability-propose`, even with zero proposals, so the pass is recorded and not repeated every turn.
- Validation:
  - the capability must be a taxonomy key;
  - the operation must be a provider id (no URL), and the agent may not propose `derived:` operations;
  - a reason is required;
  - `doc_url` must be https.
- Effects:
  - declared → discovered;
  - verified and failed tags are only annotated, never changed;
  - an unknown taxonomy key is rejected.
- Only a contract-checked request verifies. Discovery never grants permission and never calls arbitrary URLs: engines are whitelisted in `SerpApiProvider::EVIDENCE_ENGINES`, and only listed parameters are forwarded.

## 7. Recovering `SERP-5d40e9a9` (no API search)

The smoke-test evidence only exists in Desktop's evidence file (`evidence/Desktop-MR-Stabilization-2026-12-19/serp-smoke-prod/serp-evidence.json`, sha256 `0ba38493…c059b95`). Recovery validates each record before storing it:

- SerpApi provenance with a `search_id`, status `Success`;
- the ref recomputed from `search_id|query|retrieved_at`;
- `config.engine = google`;
- known organic/feature shape;
- `retrieved_at` not in the future;
- no secret;
- `json_endpoint` under `https://serpapi.com/searches/`.

It then stores the evidence with `origin=recovered`, `requests_used=0`, the original `retrieved_at` and the source file hash. If `--connection-ref` is given, it also marks `serp_snapshot/google` verified (source `recovery`). It writes no ledger row.

After the migration is deployed:

```
sudo -u www-data php artisan seo-ops:api-evidence:recover /tmp/serp-evidence.json --owner=<owner id> --connection-ref=serp:1 --dry-run
sudo -u www-data php artisan seo-ops:api-evidence:recover /tmp/serp-evidence.json --owner=<owner id> --connection-ref=serp:1 --only=SERP-5d40e9a9
```

Validated locally against the real file (sqlite, PostgreSQL 17, MySQL 8.4): 0 issues, 8 organic results, fresh until 2026-12-26T07:21:55Z. Re-running it reports `duplicate`. Desktop can do the same over the API with `api-evidence/recover`.

## 8. Desktop integration requirements

Desktop is being changed in parallel (agent-driven Quick Audit, `3f83084`). It is not modified here. To adopt the layer:

1. **Store the server ref.** Use `results[].ref` / `evidence.ref` from `serp-quick-audit`. Keep the local `serpRef()` only as a fallback for old records. The formula is the same.
2. **Read before searching.**
   - Before the agent's `serp_search` tool spends a request, call `serp-quick-audit` (or `api-evidence/serp`) with `dry_run: true`.
   - `plan.requests` is now the real cost after reuse, and `plan.reuse[]` lists the refs that are free.
   - The local "stored evidence for the same query/config is reused for free" rule can defer to the server, which covers every client.
3. **Budget.** Use `plan.budget` and `plan.credits_remaining` for the UI. Handle `api_quota_exceeded` (429): show "Chưa xác định / vượt giới hạn" and do not retry in a loop.
4. **Readiness bar.** Use `tools[].capability_tags`:
   - `verified` → tool ready;
   - `declared` / `discovered` → "chưa xác minh";
   - `failed` → error with `last_error`;
   - `stale` → re-check;
   - `unknown` → fail closed.

   Capability ≠ evidence sufficiency: keep the existing "một truy vấn chỉ là mẫu" rule.
5. **Sync local evidence once.** Post locally held SERP evidence to `api-evidence/recover` (dry run first). Duplicates are harmless.
6. **Cross-client listing.** Use `api-evidence/evidence?capability=serp_snapshot&with_payload=1` (or `refs=`) to load evidence captured on another machine.
7. **Trends / keyword ideas.**
   - Offer `api-evidence/engine` only with an Owner-visible dry run first.
   - Present Trends as relative interest (0–100), never as volume. Each payload carries `unit` and `limits`.
   - `aggregate` gives competitor domains and keyword ideas from stored evidence at no cost. They are not traffic or volume.
8. **Discovery.** Run the discovery task only when `discovery-task.status.due`, read documentation only, and post once.

## 9. Not included

- Generic custom-API adapter (per checkpoint §5: wait for a use case).
- A "kiểm tra nhẹ" button in the API Connections UI. The column only shows tags. The existing "test connection" and the Quick Audit remain the checks.
- DataForSEO / Keywords Everywhere / SE Ranking evidence adapters. They are declared only.
- A real Trends or Autocomplete request on the Owner's plan. Both stay `declared` until an Owner-approved Quick Audit.
