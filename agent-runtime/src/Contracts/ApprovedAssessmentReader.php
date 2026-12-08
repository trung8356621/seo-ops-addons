<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Contracts;

/**
 * V0.4 feedback loop: Manager-approved, website-scoped business assessments (relevance, intent, audience, …) that a
 * read delivers alongside the records it returns, so a later investigation starts from earlier approved decisions.
 * Bound by the product module that stores them (SEO-OPS: content-projects Plan V2). Optional: when unbound, reads
 * are unchanged.
 */
interface ApprovedAssessmentReader
{
    /**
     * @param  list<string>  $refs  keyword:<id> | topic:<id> | article:<id>
     * @return array<string, array<string, array{value: mixed, source: string, plan_ref: string|null, at: string}>>
     */
    public function current(int $siteId, array $refs): array;
}
