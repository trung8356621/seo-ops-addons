<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\StructuredRag;

use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalSource;

final readonly class EntityResolutionResult
{
    /**
     * @param string $status resolved | resolved_other_type | multiple_mentions | ambiguous | explicit_type_not_found | not_found | unresolved
     * @param array<string, mixed> $trace resolution_trace exposed in query_understanding
     * @param array<string, mixed> $parameters retrieval parameters after resolution
     * @param list<RetrievalSource> $sources evidence sources produced by lookup and dependent steps
     * @param list<string> $warnings
     * @param bool $handled true when the sources are entity evidence; the pipeline still completes unsatisfied plan modules (V2.5.1)
     */
    public function __construct(
        public string $status,
        public array $trace,
        public array $parameters,
        public array $sources,
        public array $warnings,
        public bool $handled,
    ) {}
}
