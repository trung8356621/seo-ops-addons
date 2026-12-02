<?php

declare(strict_types=1);

return [
    // BLR-A records issues only.
    'detection_enabled' => env('SEO_LANGUAGE_ISSUE_DETECTION_ENABLED', false),
    'shadow_mode' => env('SEO_LANGUAGE_ISSUE_SHADOW_MODE', true),
    'non_blocking' => env('SEO_LANGUAGE_ISSUE_NON_BLOCKING', false),
    'batch_threshold' => 6,

    // BLR-B/C: manual commands only; real model calls and body writes require this flag.
    'repair_enabled' => env('SEO_LANGUAGE_REPAIR_ENABLED', false),
    'routing_policy' => env('SEO_LANGUAGE_REPAIR_ROUTING_POLICY', 'free_only'),
    // Group eligibility uses batch_threshold (6); each model request carries at most this many issues.
    'request_max_issues' => 5,
    'max_attempts' => 2,
    'apply_article_statuses' => ['draft'],
    // Sent as the provider `reasoning` parameter only to candidates that support it (BLR: reasoning off).
    'candidate_reasoning' => ['enabled' => false],
];
