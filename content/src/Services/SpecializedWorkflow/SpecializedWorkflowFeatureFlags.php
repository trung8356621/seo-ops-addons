<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\SpecializedWorkflow;

final class SpecializedWorkflowFeatureFlags
{
    public function requestsEnabled(): bool { return (bool) config('specialized-workflow.requests_enabled', false); }
    public function faqEnabled(): bool { return $this->requestsEnabled() && (bool) config('specialized-workflow.faq_enabled', false); }
    public function metadataEnabled(): bool { return $this->requestsEnabled() && (bool) config('specialized-workflow.metadata_enabled', false); }
    public function featuredSnippetEnabled(): bool { return $this->requestsEnabled() && (bool) config('specialized-workflow.featured_snippet_enabled', false); }
    public function ctaTerminalEnabled(): bool { return $this->requestsEnabled() && (bool) config('specialized-workflow.cta_terminal_enabled', false); }
    /** External Agent CTA feature (independent of the Workflow graph, like the internal CTA terminal). */
    public function externalAgentCtaEnabled(): bool { return (bool) config('specialized-workflow.external_agent_cta_enabled', false); }
}
