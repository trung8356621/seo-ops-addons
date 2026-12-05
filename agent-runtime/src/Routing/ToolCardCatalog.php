<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Routing;

use RuntimeException;

/**
 * Skill Retrieval V1: version-controlled tool cards (resources/agent/seo-ops/tool-cards.json).
 * One entry per routable tool: skill, family, capability/operation binding and example phrasings.
 * JSON never names classes; execution still goes through AgentCapabilityCatalog authority.
 */
final class ToolCardCatalog
{
    public const SCHEMA = 'seo-ops.agent.tool-cards.v1';

    public const FAMILIES = ['READ', 'IMPROVE', 'GUIDANCE', 'EXECUTE'];

    /** @param array<string, mixed> $document */
    private function __construct(private readonly array $document) {}

    public static function defaultPath(): string
    {
        return dirname(__DIR__, 2).'/resources/agent/seo-ops/tool-cards.json';
    }

    public static function load(?string $path = null): self
    {
        $raw = @file_get_contents($path ?? self::defaultPath());
        $document = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($document) || ($document['schema'] ?? null) !== self::SCHEMA || ! is_array($document['tools'] ?? null)) {
            throw new RuntimeException('Tool card catalog is missing or invalid.');
        }
        foreach ($document['tools'] as $key => $tool) {
            if (! is_string($key) || ! is_array($tool) || ! in_array($tool['family'] ?? null, self::FAMILIES, true)
                || ! is_string($tool['skill'] ?? null) || (($tool['cards_vi'] ?? []) === [] && ($tool['cards_en'] ?? []) === [])) {
                throw new RuntimeException("Invalid tool card [{$key}].");
            }
        }

        return new self($document);
    }

    /**
     * Scalability tests only: Master Catalog items as extra candidates. An item with alias_of (an implemented
     * shortcut) votes for that real tool; every other item is simulated and can never execute.
     *
     * @param  array<string, array<string, mixed>>  $tools
     */
    public function withSimulated(array $tools): self
    {
        $document = $this->document;
        foreach ($tools as $key => $tool) {
            if (isset($document['tools'][$key])) {
                continue;
            }
            if (is_string($tool['alias_of'] ?? null) && isset($document['tools'][$tool['alias_of']])) {
                $target = $document['tools'][$tool['alias_of']];
                $document['tools'][$key] = [...$tool, 'skill' => $target['skill'], 'module' => $target['module'] ?? null, 'family' => 'READ',
                    'capability' => null, 'operation' => null, 'simulated' => false];
                continue;
            }
            $document['tools'][$key] = [...$tool, 'family' => 'READ', 'capability' => null, 'operation' => null, 'simulated' => true];
        }

        return new self($document);
    }

    /** @return array<string, array<string, mixed>> */
    public function tools(): array
    {
        return $this->document['tools'];
    }

    /** @return array<string, mixed>|null */
    public function tool(string $key): ?array
    {
        $tool = $this->document['tools'][$key] ?? null;

        return is_array($tool) ? $tool : null;
    }

    public function skillOf(string $key): ?string
    {
        return $this->tool($key)['skill'] ?? null;
    }

    /** @return array<string, mixed> */
    public function policy(): array
    {
        return (array) ($this->document['policy'] ?? []);
    }

    /** @return array<string, string> */
    public function lexicon(): array
    {
        $out = [];
        foreach ((array) ($this->document['lexicon'] ?? []) as $k => $v) {
            $out[InputNormalizer::fold((string) $k)] = (string) $v;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function section(string $name): array
    {
        return (array) ($this->document[$name] ?? []);
    }

    /**
     * Weighted-match groups (one or more per tool; the engine caps 12 examples per group).
     *
     * @param  list<string>  $languages  'vi', 'en'
     * @param  (callable(string, array): bool)|null  $filter
     * @return list<array{id: string, examples: list<string>, targets: list<array{ref: string, weight: int}>, enabled: bool}>
     */
    public function groups(array $languages = ['vi', 'en'], bool $foldedCopies = true, ?callable $filter = null): array
    {
        $groups = [];
        foreach ($this->tools() as $key => $tool) {
            if ($filter !== null && ! $filter($key, $tool)) {
                continue;
            }
            $cards = [];
            foreach ($languages as $language) {
                foreach ((array) ($tool['cards_'.$language] ?? []) as $card) {
                    $cards[] = (string) $card;
                    if ($foldedCopies && $language === 'vi') {
                        $cards[] = InputNormalizer::fold((string) $card);
                    }
                }
            }
            $cards = array_values(array_unique(array_filter($cards, static fn (string $c): bool => trim($c) !== '')));
            foreach (array_chunk($cards, 12) as $i => $chunk) {
                $groups[] = ['id' => substr('tc:'.$key.':'.$i, 0, 80), 'examples' => $chunk, 'targets' => [['ref' => $key, 'weight' => 100]], 'enabled' => true];
            }
        }

        return $groups;
    }
}
