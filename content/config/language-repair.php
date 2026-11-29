<?php

declare(strict_types=1);

return [
    // BLR-A only records issues. It never dispatches a repair request.
    'detection_enabled' => env('SEO_LANGUAGE_ISSUE_DETECTION_ENABLED', false),
    'shadow_mode' => env('SEO_LANGUAGE_ISSUE_SHADOW_MODE', true),
    'non_blocking' => env('SEO_LANGUAGE_ISSUE_NON_BLOCKING', false),
    'batch_threshold' => 6,
];
