<?php

declare(strict_types=1);

/*
 * Task 2A — Semantic Tag discovery / targets / confirm (Internal Link sidebar backend).
 * Thresholds validated in SEO-OPS-Internal-Link-2A-Final-Validation-2026-12-02 §3.8.
 */
return [
    'enabled' => (bool) env('SEMANTIC_TAGS_ENABLED', false),
    'timeout_seconds' => (int) env('SEMANTIC_TAGS_TIMEOUT', 20),

    // discovery
    'candidate_limit' => (int) env('SEMANTIC_TAGS_CANDIDATE_LIMIT', 300),
    'cluster_threshold' => (float) env('SEMANTIC_TAGS_CLUSTER_THRESHOLD', 0.50),
    'multi_min' => (float) env('SEMANTIC_TAGS_MULTI_MIN', 0.45),
    'multi_margin' => (float) env('SEMANTIC_TAGS_MULTI_MARGIN', 0.04),
    'title_df_high' => (float) env('SEMANTIC_TAGS_TITLE_DF_HIGH', 0.15),
    'context_chars' => 120,

    // targets
    'target_lexical_weight' => (float) env('SEMANTIC_TAGS_TARGET_LEXICAL_WEIGHT', 0.15),
    'target_csls_k' => (int) env('SEMANTIC_TAGS_TARGET_CSLS_K', 10),
    'target_limit' => 10,
    // Pool sent to Semantic per request. Cached vectors are reused there; at most max_cold_embed are encoded.
    'target_pool_limit' => (int) env('SEMANTIC_TAGS_TARGET_POOL_LIMIT', 3000),
    'target_max_cold_embed' => (int) env('SEMANTIC_TAGS_TARGET_MAX_COLD_EMBED', 64),

    // site title / heading / dictionary evidence cache (Laravel cache; key includes a data signature)
    'site_cache_ttl_seconds' => (int) env('SEMANTIC_TAGS_SITE_CACHE_TTL', 21600),
    'site_cache_max_titles' => 20000,
    'site_cache_max_phrases' => 60000,
    'site_cache_max_dictionary' => 30000,

    // confirm
    'confirm_max_phrases' => 30,
];
