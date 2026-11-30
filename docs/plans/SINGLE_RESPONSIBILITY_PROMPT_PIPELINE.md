# Single Responsibility Prompt Pipeline

Status: Phase 1 deployed. Phase 2 implemented locally behind disabled feature flags; production review/deploy pending. Phase 3 is not authorized.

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

Implemented locally behind independent flags. Reuse existing FAQ, Featured Snippet, title, meta description, and CTA owners only when workflow features request them. Prompt binding is availability, never a feature request.

Execution order:

1. Snapshot explicit specialized requests from workflow nodes.
2. Resolve canonical title; optionally run `article.title_suggestion` before Outline.
3. Outline + Vocabulary.
4. Writing, assemble, verify and persist body.
5. Optionally run Featured Snippet against the verified body.
6. Preserve existing FAQ data or run explicitly requested `article.faq.generate`; materialize exactly one `[omi_faq]` only after valid FAQ persistence. When no planned slot exists, append the placeholder after the verified body.
7. Optionally run `article.meta_description_suggestion` with the final editorial body. Existing metadata remains protected unless an explicit update workflow supplies the allow marker.
8. Run CTA at the terminal content phase. The idempotency fingerprint is captured before CTA mutation, guarded by an atomic cache lock and the existing unique article/idempotency database key.
9. Finalize.

Feature flags (all default off):

- `SEO_PHASE2_SPECIALIZED_REQUESTS_ENABLED`
- `SEO_PHASE2_FAQ_WORKFLOW_ENABLED`
- `SEO_PHASE2_METADATA_WORKFLOW_ENABLED`
- `SEO_PHASE2_FEATURED_SNIPPET_WORKFLOW_ENABLED`
- `SEO_PHASE2_CTA_TERMINAL_ENABLED`

Compatibility and rollback:

- Paid legacy r4 remains unchanged while flags are off.
- Existing FAQ and metadata are never deleted by body-only Writing.
- A specialized failure is recorded without rolling back the verified body.
- Disable the affected integration flag to roll back independently; no data/schema rollback is required.
- Writing A2 and Outline B3 remain unchanged and are not rolled out by Phase 2 source deployment.

## Phase 3 — Outline/Writing Prompt Optimization

Not implemented. After Phase 2 is stable, version the shared Writing/Outline definitions to remove redundant specialized instructions. Featured Snippet and FAQ slots are conditional on workflow feature requests. Legacy prompt versions remain replayable.
