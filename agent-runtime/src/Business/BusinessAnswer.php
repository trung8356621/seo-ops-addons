<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Business;

use Omnichannel\Addons\AgentRuntime\Response\AgentResponse;

/**
 * Bounded, provenance-carrying answer for Wave 2 capabilities.
 *
 * States keep "zero", "not synced", "unknown" and "unsupported" apart so the Agent never
 * turns missing data into a finding.
 */
final class BusinessAnswer
{
    public const OK = 'ok';
    public const EMPTY = 'empty';
    public const NOT_SYNCED = 'not_synced';
    public const MISSING_DATA = 'missing_data';
    public const UNSUPPORTED = 'unsupported';
    public const UNAVAILABLE = 'unavailable';
    public const SCOPE_REQUIRED = 'scope_required';
    public const FORBIDDEN = 'forbidden';

    public const MAX_ROWS = 25;

    /** Machine-readable payload envelope; types are the product Data Type registry ids. */
    public const DATA_SCHEMA = 'agent.typed-data.v1';
    public const PRODUCT_ID = 'seo-ops';

    /** @var list<string> */
    private array $lines = [];


    /** @var list<string> */
    private array $notes = [];

    /** @var list<array<string, mixed>> */
    private array $datasets = [];

    /** @var array<string, mixed> */
    private array $summary = [];

    private function __construct(
        private readonly string $capability,
        private readonly string $state,
        private readonly string $title,
        private readonly string $service,
    ) {}

    public static function make(string $capability, string $state, string $title, string $service): self
    {
        return new self($capability, $state, $title, $service);
    }

    public static function notice(string $capability, string $state, string $text, string $service = 'agent_runtime'): AgentResponse
    {
        return self::make($capability, $state, '', $service)->line($text)->toResponse();
    }

    public function line(string $text): self
    {
        $text = trim($text);
        if ($text !== '') {
            $this->lines[] = $text;
        }

        return $this;
    }

    public function note(string $text): self
    {
        $text = trim($text);
        if ($text !== '') {
            $this->notes[] = $text;
        }

        return $this;
    }

    /**
     * Typed dataset. Items keep raw values (not labels) and typed refs; `pagination` says how complete it is.
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function dataset(string $type, string $kind, array $items, ?int $total = null, int $maxRows = self::MAX_ROWS): self
    {
        $items = array_values($items);
        $total ??= count($items);
        $shown = array_slice($items, 0, max(1, $maxRows));
        $this->datasets[] = [
            'type' => $type,
            'type_schema' => 'seo.type.'.$type.'.v1',
            'kind' => $kind,
            'items' => $shown,
            'total' => $total,
            'truncated' => $total > count($shown),
            'pagination' => self::pagination(count($shown), $total, $maxRows, 0),
        ];

        return $this;
    }

    /** @param array<string, mixed> $values  raw headline numbers of the answer */
    public function summary(array $values): self
    {
        $this->summary = array_merge($this->summary, $values);

        return $this;
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        $data = [
            'schema' => self::DATA_SCHEMA,
            'product_id' => self::PRODUCT_ID,
            'capability' => $this->capability,
            'state' => $this->state,
            'source' => $this->service,
            'datasets' => $this->datasets,
        ];
        if ($this->summary !== []) {
            $data['summary'] = $this->summary;
        }
        if ($this->title !== '') {
            $data['title'] = $this->title;
        }
        if ($this->lines !== []) {
            $data['explanations'] = $this->lines;
        }
        if ($this->notes !== []) {
            $data['notes'] = $this->notes;
        }

        return $data;
    }

    /**
     * Structured data only (Routing -> Skill -> Data). The client Output Layer or native provider writes the
     * answer; the message stays empty and there are no Markdown blocks.
     */
    public function toResponse(): AgentResponse
    {
        return new AgentResponse('', [], [], [[
            'name' => $this->capability,
            'status' => $this->state,
            'request' => $this->service,
        ]], $this->data());
    }

    /**
     * Explicit completeness of one page of records.
     *
     * @return array{limit: int, offset: int, returned: int, total: int, complete: bool, next_offset: ?int}
     */
    public static function pagination(int $returned, int $total, int $limit, int $offset): array
    {
        $complete = $offset + $returned >= $total;

        return [
            'limit' => $limit,
            'offset' => $offset,
            'returned' => $returned,
            'total' => $total,
            'complete' => $complete,
            'next_offset' => $complete ? null : $offset + $returned,
        ];
    }
}
