# Single Responsibility Prompt Pipeline

Status: Phase 1 implementation in progress. Phase 2 and Phase 3 are not authorized yet.

## Invariants

- One shared Writing Prompt serves Paid Single and Free Split.
- Writer owns article prose from Outline, vocabulary, tone, and evidence context only.
- `body_only_v1` is opt-in for Paid Single; legacy Paid Create remains unchanged.
- Free Split always uses `body_only_v1`.
- Existing title resolution and business fallbacks remain unchanged.
- Existing metadata and FAQ data must never be deleted or overwritten by body-only Writing.
- No phase may change Writing Unit grouping, enforce exact word counts, or add implicit AI calls.

## Phase 1 — Responsibility Isolation and body-only contract

Introduce the versioned `writing_contract` execution variable and enforce the body-only responsibility contract at the provider boundary. Remove conflicting legacy output/FAQ/CTA instructions only for `body_only_v1`. Preserve the version through run settings, history, section checkpoints, retry/rerun variables, and Prompt Replay. Keep legacy parsing available for executions without the marker.

Acceptance: Free Split and opt-in Paid compile body-only; Paid legacy remains unchanged; title/meta/FAQ business data is preserved; AI call count, retry policy, split planning, and Prompt Definition production remain unchanged.

Rollback: stop stamping/passing `body_only_v1`. No schema or stored business data rollback is required.

## Phase 2 — Specialized Workflow Integration

Not implemented. Reuse existing FAQ, Featured Snippet, title, meta description, and CTA owners only when workflow features request them. FAQ placeholder materializes only with persisted FAQ data. CTA must execute exactly once across new and legacy paths.

## Phase 3 — Outline/Writing Prompt Optimization

Not implemented. After Phase 2 is stable, version the shared Writing/Outline definitions to remove redundant specialized instructions. Featured Snippet and FAQ slots are conditional on workflow feature requests. Legacy prompt versions remain replayable.
