<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Catalog\Skill;

/**
 * M3: the real product catalog as extra retrieval candidates (replaces the simulated benchmark catalog).
 *
 * A read skill executable in this runtime mode votes for its first routable capability (alias_of): active skills
 * always, testing skills only in QA mode. Every other skill (testing outside QA, planned, development, disabled,
 * and every write skill) is recognisable but unavailable: it is marked simulated, so retrieval can answer
 * "not available yet" and the skill can never execute.
 */
final class SkillRetrievalCandidates
{
    public const KEY_PREFIX = 'skill.';

    public function __construct(private readonly SkillCatalog $catalog, private readonly bool $qaMode = false) {}

    /** @return array<string, array<string, mixed>> entries for ToolCardCatalog::withSimulated() */
    public function entries(): array
    {
        $out = [];
        foreach ($this->catalog->skills() as $id => $skill) {
            $vi = array_values(array_filter((array) ($skill['retrieval_text']['vi'] ?? []), 'is_string'));
            $en = array_values(array_filter((array) ($skill['retrieval_text']['en'] ?? []), 'is_string'));
            if ($vi === [] && $en === []) {
                continue;
            }
            $entry = [
                'skill' => 'unavailable',
                'module' => $skill['module'] ?? null,
                'catalog_skill_id' => $id,
                'catalog_status' => $skill['status'] ?? null,
                'access_mode' => $skill['access_mode'] ?? null,
                'cards_vi' => $vi,
                'cards_en' => $en,
            ];
            $alias = $this->routableCapability($id);
            if ($alias !== null) {
                $entry['alias_of'] = $alias;
            }
            $out[self::KEY_PREFIX.$id] = $entry;
        }

        return $out;
    }

    private function routableCapability(string $id): ?string
    {
        if (! $this->catalog->isRuntimeExecutable($id, $this->qaMode)) {
            return null;
        }
        foreach ((array) ($this->catalog->skill($id)['capabilities'] ?? []) as $cap) {
            if (is_array($this->catalog->capability((string) $cap)['card'] ?? null)) {
                return (string) $cap;
            }
        }

        return null;
    }
}
