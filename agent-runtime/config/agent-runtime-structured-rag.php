<?php

/*
| Internal Agent on Structured RAG V2.5.1 (release readiness, option B).
|
| mode:
|   off    (default) Internal Agent runs V1 exactly as before; the adapter is never called.
|   shadow V1 answers the user. Afterwards the Structured RAG pipeline prepares input for the same
|          turn (deterministic retrieval only: no Decision/Answer model call, no tool, no mutation)
|          and a compact comparison is stored in the run's internal diagnostics.
|   on     eligible site-scoped read questions are answered from Structured RAG V2.5.1: factual
|          questions directly, analysis questions with the existing Answer Model gateway (same model
|          configuration, tier, paid consent and cost tracking). Everything else stays on V1.
|
| Rollback to V1: set AGENT_RUNTIME_STRUCTURED_RAG_INTERNAL=off. Config is not cached on the
| current hosts, so it applies on the next request; run `php artisan config:cache` if caching is on.
*/
return [
    'internal' => [
        'mode' => env('AGENT_RUNTIME_STRUCTURED_RAG_INTERNAL', 'off'),
        // Optional canary: comma-separated site ids. Empty = every site the user can already access.
        'site_ids' => env('AGENT_RUNTIME_STRUCTURED_RAG_SITE_IDS', ''),
        // Shadow only: fraction of eligible turns that also run the pipeline (0.0 - 1.0).
        'shadow_sample_rate' => env('AGENT_RUNTIME_STRUCTURED_RAG_SHADOW_SAMPLE_RATE', 1.0),
    ],
];
