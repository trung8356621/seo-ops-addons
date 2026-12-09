<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use InvalidArgumentException;

/**
 * Skill Node Catalog contract (WP2). Nodes are Agent-derived from Industry Context; never hardcode industry axes.
 */
final class IndustrySkillCatalogSchema
{
    public const VERSION = 'skill_catalog.v1';

    public const LIFECYCLE = ['active', 'retired', 'candidate'];

    /**
     * @param  array<string, mixed>  $payload
     * @return array{schema_version: string, nodes: list<array<string, mixed>>}
     */
    public static function validated(array $payload): array
    {
        $version = trim((string) ($payload['schema_version'] ?? self::VERSION));
        if ($version !== self::VERSION) {
            throw new InvalidArgumentException('SKILL_CATALOG_SCHEMA: schema_version must be '.self::VERSION.'.');
        }
        $nodesIn = $payload['nodes'] ?? null;
        if (! is_array($nodesIn)) {
            throw new InvalidArgumentException('SKILL_CATALOG_SCHEMA: nodes must be an array.');
        }
        if ($nodesIn === []) {
            throw new InvalidArgumentException('SKILL_CATALOG_SCHEMA: at least one skill node is required.');
        }

        $seen = [];
        $nodes = [];
        foreach ($nodesIn as $i => $raw) {
            if (! is_array($raw)) {
                throw new InvalidArgumentException("SKILL_CATALOG_SCHEMA: nodes[{$i}] must be an object.");
            }
            $name = trim((string) ($raw['name'] ?? ''));
            if ($name === '') {
                throw new InvalidArgumentException("SKILL_CATALOG_SCHEMA: nodes[{$i}].name is required.");
            }
            $id = self::stableId((string) ($raw['id'] ?? ''), 'node', $name);
            if (isset($seen[$id])) {
                throw new InvalidArgumentException("SKILL_CATALOG_SCHEMA: duplicate node id [{$id}].");
            }
            $seen[$id] = true;
            $parent = isset($raw['parent_id']) && $raw['parent_id'] !== null && $raw['parent_id'] !== ''
                ? self::stableId((string) $raw['parent_id'], 'node', (string) $raw['parent_id'])
                : null;
            $status = strtolower(trim((string) ($raw['status'] ?? 'active')));
            if (! in_array($status, self::LIFECYCLE, true)) {
                $status = 'active';
            }
            $topics = self::topics(is_array($raw['topics'] ?? null) ? $raw['topics'] : []);
            $nodes[] = [
                'id' => $id,
                'name' => mb_substr($name, 0, 200),
                'description' => mb_substr(trim((string) ($raw['description'] ?? '')), 0, 2000),
                'parent_id' => $parent,
                'status' => $status,
                'knowledge_refs' => self::stringList($raw['knowledge_refs'] ?? [], 40, 120),
                'provenance' => self::provenance(is_array($raw['provenance'] ?? null) ? $raw['provenance'] : []),
                'topics' => $topics,
            ];
        }

        foreach ($nodes as $node) {
            if ($node['parent_id'] !== null && ! isset($seen[$node['parent_id']])) {
                throw new InvalidArgumentException("SKILL_CATALOG_SCHEMA: parent_id [{$node['parent_id']}] not found.");
            }
        }
        self::assertNoCircularParents($nodes);

        $synthesisMode = strtolower(trim((string) ($payload['synthesis_mode'] ?? '')));
        if ($synthesisMode !== '' && ! in_array($synthesisMode, ['scaffold', 'semantic'], true)) {
            throw new InvalidArgumentException('SKILL_CATALOG_SCHEMA: synthesis_mode must be scaffold|semantic when set.');
        }

        $out = [
            'schema_version' => self::VERSION,
            'nodes' => array_values($nodes),
        ];
        if ($synthesisMode !== '') {
            $out['synthesis_mode'] = $synthesisMode;
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $nodes */
    public static function assertNoCircularParents(array $nodes): void
    {
        $parentOf = [];
        foreach ($nodes as $node) {
            $parentOf[(string) $node['id']] = $node['parent_id'] !== null ? (string) $node['parent_id'] : null;
        }
        foreach (array_keys($parentOf) as $start) {
            $seen = [];
            $cur = $start;
            while ($cur !== null) {
                if (isset($seen[$cur])) {
                    throw new InvalidArgumentException("SKILL_CATALOG_SCHEMA: circular hierarchy at [{$start}].");
                }
                $seen[$cur] = true;
                $cur = $parentOf[$cur] ?? null;
            }
        }
    }

    /** @param array<string, mixed>|null $provenance */
    public static function isSemanticProvenance(?array $provenance): bool
    {
        if (! is_array($provenance)) {
            return false;
        }
        $mode = strtolower(trim((string) ($provenance['synthesis_mode'] ?? '')));
        if ($mode === 'semantic') {
            return true;
        }
        $gen = strtolower(trim((string) ($provenance['generator'] ?? '')));

        return in_array($gen, ['semantic', 'agent_semantic', 'native_semantic', 'api_semantic'], true);
    }

    /**
     * Preserve prior node/topic/idea ids when merging a new draft over an active catalog.
     *
     * @param  array{schema_version?: string, nodes?: list<array<string, mixed>>}  $incoming
     * @param  array{schema_version?: string, nodes?: list<array<string, mixed>>}|null  $previous
     * @return array{schema_version: string, nodes: list<array<string, mixed>>}
     */
    public static function mergeStableIds(array $incoming, ?array $previous): array
    {
        $validated = self::validated($incoming);
        if ($previous === null || ! is_array($previous['nodes'] ?? null)) {
            return $validated;
        }
        $prevByName = [];
        foreach ($previous['nodes'] as $n) {
            if (! is_array($n)) {
                continue;
            }
            $key = mb_strtolower(trim((string) ($n['name'] ?? '')));
            if ($key !== '' && ! isset($prevByName[$key])) {
                $prevByName[$key] = $n;
            }
        }
        foreach ($validated['nodes'] as &$node) {
            $key = mb_strtolower($node['name']);
            $prev = $prevByName[$key] ?? null;
            if ($prev && is_string($prev['id'] ?? null) && $prev['id'] !== '') {
                $node['id'] = (string) $prev['id'];
            }
            $prevTopics = [];
            foreach (is_array($prev['topics'] ?? null) ? $prev['topics'] : [] as $t) {
                if (! is_array($t)) {
                    continue;
                }
                $tk = mb_strtolower(trim((string) ($t['name'] ?? '')));
                if ($tk !== '') {
                    $prevTopics[$tk] = $t;
                }
            }
            foreach ($node['topics'] as &$topic) {
                $tk = mb_strtolower($topic['name']);
                $pt = $prevTopics[$tk] ?? null;
                if ($pt && is_string($pt['id'] ?? null) && $pt['id'] !== '') {
                    $topic['id'] = (string) $pt['id'];
                }
                $prevIdeas = [];
                foreach (is_array($pt['ideas'] ?? null) ? $pt['ideas'] : [] as $idea) {
                    if (! is_array($idea)) {
                        continue;
                    }
                    $ik = mb_strtolower(trim((string) ($idea['name'] ?? '')));
                    if ($ik !== '') {
                        $prevIdeas[$ik] = $idea;
                    }
                }
                foreach ($topic['ideas'] as &$idea) {
                    $ik = mb_strtolower($idea['name']);
                    $pi = $prevIdeas[$ik] ?? null;
                    if ($pi && is_string($pi['id'] ?? null) && $pi['id'] !== '') {
                        $idea['id'] = (string) $pi['id'];
                    }
                }
                unset($idea);
            }
            unset($topic);
        }
        unset($node);

        return self::validated($validated);
    }

    /** @param list<mixed> $topics
     * @return list<array<string, mixed>>
     */
    private static function topics(array $topics): array
    {
        $out = [];
        $seen = [];
        foreach (array_slice($topics, 0, 80) as $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $name = trim((string) ($raw['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $id = self::stableId((string) ($raw['id'] ?? ''), 'topic', $name);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $ideas = [];
            $ideaSeen = [];
            foreach (array_slice(is_array($raw['ideas'] ?? null) ? $raw['ideas'] : [], 0, 80) as $ideaRaw) {
                if (! is_array($ideaRaw)) {
                    continue;
                }
                $iname = trim((string) ($ideaRaw['name'] ?? ''));
                if ($iname === '') {
                    continue;
                }
                $iid = self::stableId((string) ($ideaRaw['id'] ?? ''), 'idea', $iname);
                if (isset($ideaSeen[$iid])) {
                    continue;
                }
                $ideaSeen[$iid] = true;
                $ideas[] = [
                    'id' => $iid,
                    'name' => mb_substr($iname, 0, 200),
                    'description' => mb_substr(trim((string) ($ideaRaw['description'] ?? '')), 0, 1000),
                    'status' => in_array(strtolower(trim((string) ($ideaRaw['status'] ?? 'active'))), self::LIFECYCLE, true)
                        ? strtolower(trim((string) ($ideaRaw['status'] ?? 'active')))
                        : 'active',
                    'knowledge_refs' => self::stringList($ideaRaw['knowledge_refs'] ?? [], 20, 120),
                ];
            }
            $out[] = [
                'id' => $id,
                'name' => mb_substr($name, 0, 200),
                'description' => mb_substr(trim((string) ($raw['description'] ?? '')), 0, 1000),
                'status' => in_array(strtolower(trim((string) ($raw['status'] ?? 'active'))), self::LIFECYCLE, true)
                    ? strtolower(trim((string) ($raw['status'] ?? 'active')))
                    : 'active',
                'knowledge_refs' => self::stringList($raw['knowledge_refs'] ?? [], 20, 120),
                'ideas' => $ideas,
            ];
        }

        return $out;
    }

    /** @param array<string, mixed> $p
     * @return array{sources: list<string>, refs: list<string>, classification: list<string>}
     */
    private static function provenance(array $p): array
    {
        $sources = self::stringList($p['sources'] ?? [], 8, 32);
        $allowed = ['core', 'discovery', 'breakout', 'match'];
        $sources = array_values(array_filter($sources, static fn (string $s): bool => in_array(strtolower($s), $allowed, true)));

        return [
            'sources' => array_map('strtolower', $sources),
            'refs' => self::stringList($p['refs'] ?? [], 40, 160),
            'classification' => array_values(array_filter(
                array_map('strtolower', self::stringList($p['classification'] ?? [], 8, 32)),
                static fn (string $c): bool => in_array($c, ['core', 'discovery', 'breakout'], true)
            )),
        ];
    }

    /** @param mixed $value
     * @return list<string>
     */
    private static function stringList(mixed $value, int $max, int $len): array
    {
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach (array_slice($value, 0, $max) as $item) {
            $s = trim((string) $item);
            if ($s === '') {
                continue;
            }
            $out[] = mb_substr($s, 0, $len);
        }

        return array_values(array_unique($out));
    }

    private static function stableId(string $raw, string $prefix, string $seed = ''): string
    {
        $id = trim($raw);
        if ($id !== '' && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:-]{1,79}$/', $id) === 1) {
            return $id;
        }
        $basis = trim($seed) !== '' ? $seed : $raw;

        return $prefix.'_'.substr(hash('sha256', $prefix.'|'.mb_strtolower($basis)), 0, 16);
    }
}
