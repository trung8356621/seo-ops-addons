<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\PlanV2;

use Omnichannel\Addons\AgentRuntime\Contracts\ApprovedAssessmentReader;

/**
 * V0.4 feedback loop adapter: exposes the current (non-superseded) Plan V2 assessments to agent reads.
 * Bound only when agent-runtime is installed (see ContentProjectsServiceProvider).
 */
final class PlanV2ApprovedAssessmentReader implements ApprovedAssessmentReader
{
    public function __construct(private readonly PlanV2AssessmentService $assessments) {}

    public function current(int $siteId, array $refs): array
    {
        return $this->assessments->current($siteId, $refs);
    }
}
