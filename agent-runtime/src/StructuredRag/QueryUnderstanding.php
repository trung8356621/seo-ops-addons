<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\StructuredRag;

final readonly class QueryUnderstanding
{
    /**
     * @param list<string> $dataRequirements
     * @param list<string> $entities
     * @param list<string> $limitations
     * @param array<string, scalar|null> $parameters
     * @param array<string, mixed> $resolvedContext
     */
    public function __construct(
        public string $intent,
        public bool $requiresRetrieval,
        public bool $requiresAnalysis,
        public string $scope,
        public string $depth,
        public array $dataRequirements,
        public array $entities,
        public array $parameters,
        public array $resolvedContext,
        public array $limitations = [],
        public array $resolutionTrace = [],
    ) {}

    /**
     * @param array<string, mixed> $trace
     * @param array<string, scalar|null> $parameters
     */
    public function withResolution(array $trace, array $parameters): self
    {
        return new self(
            $this->intent,
            $this->requiresRetrieval,
            $this->requiresAnalysis,
            $this->scope,
            $this->depth,
            $this->dataRequirements,
            $this->entities,
            $parameters,
            $this->resolvedContext,
            $this->limitations,
            $trace,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $out = get_object_vars($this);
        unset($out['resolutionTrace']);
        $out['resolution_trace'] = $this->resolutionTrace === [] ? null : $this->resolutionTrace;

        return $out;
    }
}
