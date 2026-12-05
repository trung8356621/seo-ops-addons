<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Catalog\Skill;

/**
 * Generates the runtime routing artefacts from a product Skill Catalog, so example phrases, operations and groups
 * are defined once. The generated documents keep the existing runtime formats (tool cards for Skill Retrieval,
 * routing document for the weighted router); the runtime keeps loading those files unchanged.
 */
final class SkillCatalogCompiler
{
    public function __construct(private readonly SkillCatalog $catalog) {}

    /** @return array<string, mixed> tool-card document */
    public function toolCards(): array
    {
        $caps = $this->catalog->document('capabilities');
        $policy = $this->catalog->document('retrieval_policy');
        $tools = [];
        foreach ($this->catalog->capabilities() as $id => $cap) {
            $card = $cap['card'] ?? null;
            if (! is_array($card)) {
                continue; // direct capability, not routed by cards
            }
            $tools[$id] = ['skill' => $cap['implicit_skill'] ?? 'out_of_scope', ...$card,
                'cards_vi' => array_values((array) ($cap['examples']['vi'] ?? [])), 'cards_en' => array_values((array) ($cap['examples']['en'] ?? []))];
        }

        return [
            'schema' => $caps['tool_card_schema'] ?? null,
            'revision' => $caps['tool_card_revision'] ?? null,
            'policy' => $policy['policy'] ?? [],
            'lexicon' => $policy['lexicon'] ?? [],
            'context' => $policy['context'] ?? [],
            'execution' => $policy['execution'] ?? [],
            'tools' => $tools,
        ];
    }

    /** @return array<string, mixed> routing document (service, operations, groups) */
    public function routing(): array
    {
        $groups = $this->catalog->document('routing_groups');
        $operations = [];
        foreach ((array) ($groups['operation_order'] ?? []) as $id) {
            $op = $this->catalog->capability((string) $id)['routing_operation'] ?? null;
            if (is_array($op)) {
                $operations[(string) $id] = $op;
            }
        }
        foreach ($this->catalog->capabilities() as $id => $cap) {
            if (is_array($cap['routing_operation'] ?? null) && ! isset($operations[$id])) {
                $operations[$id] = $cap['routing_operation'];
            }
        }
        $out = ['service' => $groups['service'] ?? null, 'revision' => $groups['revision'] ?? null, 'operations' => $operations];
        foreach ($groups as $key => $value) {
            if (! in_array($key, ['schema', 'product_id', 'version', 'service', 'revision', 'operation_order'], true)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** JSON in the repository's style for generated files (2-space indent, unescaped unicode and slashes). */
    public static function encode(array $document): string
    {
        $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

        return preg_replace_callback('/^( +)/m', static fn (array $m): string => str_repeat(' ', intdiv(strlen($m[1]), 2)), $json)."\n";
    }
}
