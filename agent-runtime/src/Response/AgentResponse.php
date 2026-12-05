<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Response;

final readonly class AgentResponse
{
    /**
     * @param  list<array<string, mixed>>  $blocks
     * @param  list<array<string, mixed>>  $actions
     * @param  list<array<string, mixed>>  $sources
     * @param  array<string, mixed>  $data  optional machine-readable typed payload (agent.typed-data.v1); presentation stays in message/blocks
     */
    public function __construct(
        public string $message,
        public array $blocks,
        public array $actions,
        public array $sources,
        public array $data = [],
    ) {}

    /** @param array<string, mixed> $data */
    public function withData(array $data): self
    {
        return new self($this->message, $this->blocks, $this->actions, $this->sources, $data);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'message' => $this->message,
            'blocks' => $this->blocks,
            'actions' => $this->actions,
            'sources' => $this->sources,
        ];
        if ($this->data !== []) {
            $payload['data'] = $this->data;
        }
        $public = (new AgentPublicPayloadSanitizer())->sanitize($payload);

        return is_array($public) ? $public : [
            'message' => $this->message,
            'blocks' => $this->blocks,
            'actions' => $this->actions,
            'sources' => [],
        ];
    }
}
