<?php

declare(strict_types=1);

return [
    'requests_enabled' => (bool) env('SEO_PHASE2_SPECIALIZED_REQUESTS_ENABLED', false),
    'faq_enabled' => (bool) env('SEO_PHASE2_FAQ_WORKFLOW_ENABLED', false),
    'metadata_enabled' => (bool) env('SEO_PHASE2_METADATA_WORKFLOW_ENABLED', false),
    'featured_snippet_enabled' => (bool) env('SEO_PHASE2_FEATURED_SNIPPET_WORKFLOW_ENABLED', false),
    'cta_terminal_enabled' => (bool) env('SEO_PHASE2_CTA_TERMINAL_ENABLED', false),
    // External Agent CTA Automation (specialized feature "cta"). Off: contract / fingerprint unchanged.
    'external_agent_cta_enabled' => (bool) env('SEO_EXTERNAL_AGENT_CTA_ENABLED', false),
];
