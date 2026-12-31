<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Keywords;

/**
 * What changed for the keywords of a website between two versions of its strategy (no database, no AI).
 *
 * Only a change of what a topic is about counts: its name, aim, readers, scope or limits, or a topic that came or left
 * (added, paused, moved to or from another website). Suggested keywords, article ideas, knowledge groups added to a topic
 * and technical fields are read fresh every time, so a change of those asks for no new survey.
 */
final class StrategyDifference
{
    private const CONTENT_FIELDS = ['name', 'goal', 'focus', 'audience', 'content_scope', 'limits'];

    /** @var array<string, true> knowledge groups a changed topic had or has */
    private array $groups = [];

    /** @var array{added: list<string>, removed: list<string>, changed: list<string>} topic ids */
    public readonly array $topics;

    /**
     * @param  list<array<string, mixed>>  $before
     * @param  list<array<string, mixed>>  $after
     */
    public function __construct(array $before, array $after)
    {
        [$old, $new] = [self::inUse($before), self::inUse($after)];
        $changed = [];
        foreach (array_intersect_key($new, $old) as $id => $d) {
            if (self::fingerprint($d) !== self::fingerprint($old[$id])) {
                $changed[$id] = $d;
            }
        }
        $added = array_diff_key($new, $old);
        $removed = array_diff_key($old, $new);
        foreach ([$added, $removed, $changed, array_intersect_key($old, $changed)] as $list) {
            foreach ($list as $d) {
                foreach ((array) ($d['skill_node_ids'] ?? []) as $node) {
                    $this->groups[(string) $node] = true;
                }
            }
        }
        $this->topics = ['added' => array_map('strval', array_keys($added)), 'removed' => array_map('strval', array_keys($removed)), 'changed' => array_map('strval', array_keys($changed))];
    }

    public function touches(?string $group): bool
    {
        return $group !== null && isset($this->groups[$group]);
    }

    public function none(): bool
    {
        return $this->topics === ['added' => [], 'removed' => [], 'changed' => []];
    }

    /** The same text for the same content, whatever website or version it is in. @param array<string, mixed> $topic */
    public static function fingerprint(array $topic): string
    {
        $text = array_map(static fn (string $f): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) ($topic[$f] ?? '')))), self::CONTENT_FIELDS);

        return hash('sha256', implode("\n", $text));
    }

    /** @param list<array<string, mixed>> $topics @return array<string, array<string, mixed>> */
    private static function inUse(array $topics): array
    {
        $out = [];
        foreach ($topics as $d) {
            if (is_array($d) && is_string($d['id'] ?? null) && ($d['status'] ?? 'active') === 'active') {
                $out[$d['id']] = $d;
            }
        }

        return $out;
    }
}
