<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Catalog\Skill;

/**
 * Structural rules for a product Skill Catalog. Returns human-readable errors; an empty list means valid.
 * Product independent: only the catalog contract is checked, never a product's business meaning.
 */
final class SkillCatalogValidator
{
    private const FAMILIES = ['READ', 'IMPROVE', 'GUIDANCE', 'EXECUTE'];

    /**
     * @param  (callable(string): bool)|null  $capabilityKnown  optional runtime authority check (e.g. the capability catalog)
     * @return list<string>
     */
    public function validate(SkillCatalog $catalog, ?callable $capabilityKnown = null): array
    {
        $errors = [];
        $product = $catalog->productId();
        foreach ($catalog->manifest()['files'] as $name => $file) {
            $doc = $catalog->document((string) $name);
            if (($doc['product_id'] ?? null) !== $product) {
                $errors[] = "{$file}: product_id must be {$product}";
            }
        }
        $errors = [...$errors, ...$this->duplicates($catalog)];

        foreach ($catalog->dataTypes() as $id => $type) {
            if (($type['product_id'] ?? null) !== $product) {
                $errors[] = "data type {$id}: product_id mismatch";
            }
            if (! in_array($type['kind'] ?? null, (array) ($catalog->document('data_types')['kinds'] ?? []), true)) {
                $errors[] = "data type {$id}: unknown kind";
            }
            if (! is_string($type['schema'] ?? null) || $type['schema'] === '') {
                $errors[] = "data type {$id}: schema id required";
            }
            foreach ((array) ($type['write_operations'] ?? []) as $op) {
                $operation = $catalog->writeOperations()[$op] ?? null;
                if ($operation === null || ($operation['data_type'] ?? null) !== $id) {
                    $errors[] = "data type {$id}: write operation {$op} missing or bound to another type";
                }
            }
            if (($type['kind'] ?? null) !== 'entity' && (array) ($type['write_operations'] ?? []) !== []) {
                $errors[] = "data type {$id}: only entities may have write operations";
            }
        }

        $contractsOnly = ($catalog->document('write_operations')['contracts_only'] ?? false) === true;
        foreach ($catalog->writeOperations() as $id => $op) {
            if (($op['product_id'] ?? null) !== $product) {
                $errors[] = "write operation {$id}: product_id mismatch";
            }
            if ($catalog->dataType((string) ($op['data_type'] ?? '')) === null) {
                $errors[] = "write operation {$id}: unknown data type";
            }
            if (($op['approval'] ?? null) !== 'plan') {
                $errors[] = "write operation {$id}: approval must be plan";
            }
            if ($contractsOnly && ($op['handler'] ?? null) !== null) {
                $errors[] = "write operation {$id}: handler must stay null while the registry is contracts only";
            }
            if (! in_array($op['status'] ?? null, SkillCatalog::STATUSES, true)) {
                $errors[] = "write operation {$id}: unknown status";
            }
        }

        foreach ($catalog->capabilities() as $id => $cap) {
            if (($cap['product_id'] ?? null) !== $product) {
                $errors[] = "capability {$id}: product_id mismatch";
            }
            if (! in_array($cap['family'] ?? null, self::FAMILIES, true)) {
                $errors[] = "capability {$id}: unknown family";
            }
            if (! in_array($cap['access_mode'] ?? null, SkillCatalog::ACCESS_MODES, true)) {
                $errors[] = "capability {$id}: access_mode must be read or write";
            } elseif (($cap['access_mode'] === 'read') === (($cap['family'] ?? null) === 'EXECUTE')) {
                $errors[] = "capability {$id}: access_mode contradicts its family";
            }
            foreach ((array) ($cap['output_types'] ?? []) as $type) {
                if ($catalog->dataType((string) $type) === null) {
                    $errors[] = "capability {$id}: unknown output type {$type}";
                }
            }
            if (is_array($cap['card'] ?? null) && ((array) ($cap['examples']['vi'] ?? []) === [] && (array) ($cap['examples']['en'] ?? []) === [])) {
                $errors[] = "capability {$id}: a routable card needs examples";
            }
            foreach ((array) ($cap['skill_ids'] ?? []) as $skillId) {
                $skill = $catalog->skill((string) $skillId);
                if ($skill === null || ! in_array($id, [...(array) ($skill['capabilities'] ?? []), ...(array) ($skill['reads_for_plan'] ?? [])], true)) {
                    $errors[] = "capability {$id}: skill {$skillId} does not reference it";
                }
            }
        }

        foreach ($catalog->skills() as $id => $skill) {
            $errors = [...$errors, ...$this->skill($catalog, $id, $skill, $capabilityKnown)];
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $skill
     * @return list<string>
     */
    private function skill(SkillCatalog $catalog, string $id, array $skill, ?callable $capabilityKnown): array
    {
        $errors = [];
        if (($skill['product_id'] ?? null) !== $catalog->productId()) {
            $errors[] = "skill {$id}: product_id mismatch";
        }
        $status = $skill['status'] ?? null;
        $access = $skill['access_mode'] ?? null;
        if (! in_array($status, SkillCatalog::STATUSES, true)) {
            $errors[] = "skill {$id}: unknown status";
        }
        if (! in_array($access, SkillCatalog::ACCESS_MODES, true)) {
            $errors[] = "skill {$id}: unknown access mode";
        }
        $caps = (array) ($skill['capabilities'] ?? []);
        if ($access === 'write' && $caps !== []) {
            // A write skill never dispatches a handler from a question; it may only read for a Plan.
            $errors[] = "skill {$id}: write skills must not declare dispatchable capabilities";
        }
        if ($access === 'read' && in_array($status, SkillCatalog::EXECUTABLE_STATUSES, true) && $caps === []) {
            $errors[] = "skill {$id}: {$status} read skill needs a capability";
        }
        foreach ([...$caps, ...(array) ($skill['optional_capabilities'] ?? []), ...(array) ($skill['reads_for_plan'] ?? [])] as $cap) {
            $definition = $catalog->capability((string) $cap);
            if ($definition === null) {
                $errors[] = "skill {$id}: unknown capability {$cap}";
            } elseif (($definition['access_mode'] ?? null) !== 'read' || ! in_array($definition['family'] ?? null, ['READ', 'IMPROVE', 'GUIDANCE'], true)) {
                $errors[] = "skill {$id}: capability {$cap} is not a read capability";
            }
            if ($capabilityKnown !== null && ! $capabilityKnown((string) $cap)) {
                $errors[] = "skill {$id}: capability {$cap} is not known to the runtime";
            }
        }
        foreach ((array) ($skill['output_types'] ?? []) as $type) {
            if ($catalog->dataType((string) $type) === null) {
                $errors[] = "skill {$id}: unknown output type {$type}";
            }
        }
        if ($access === 'read' && in_array($status, SkillCatalog::EXECUTABLE_STATUSES, true) && (array) ($skill['output_types'] ?? []) === []) {
            $errors[] = "skill {$id}: executable read skill must declare output types";
        }
        if ($access === 'read' && ! is_array($skill['semantic_tags'] ?? null)) {
            $errors[] = "skill {$id}: read skill needs semantic tags";
        }

        return $errors;
    }

    /** @return list<string> */
    private function duplicates(SkillCatalog $catalog): array
    {
        $errors = [];
        foreach ([['skills', 'skills'], ['capabilities', 'capabilities'], ['data_types', 'data_types'], ['write_operations', 'operations']] as [$doc, $list]) {
            $seen = [];
            foreach ((array) ($catalog->document($doc)[$list] ?? []) as $entry) {
                $id = is_array($entry) ? ($entry['id'] ?? null) : null;
                if (! is_string($id) || $id === '') {
                    $errors[] = "{$doc}: entry without id";
                } elseif (isset($seen[$id])) {
                    $errors[] = "{$doc}: duplicate id {$id}";
                }
                $seen[(string) $id] = true;
            }
        }

        return $errors;
    }
}
