<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

/**
 * Compares two research contents (snapshot.content or a session under review) finding by finding, matched on
 * section + stable key. Pure.
 */
final class MarketResearchComparator
{
    /**
     * @param  array<string, mixed>  $base  {sections: {section: {findings: list}}, sources?: list}
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $labels  {base: {...}, target: {...}}
     * @return array<string, mixed>
     */
    public function compare(array $base, array $target, array $labels = []): array
    {
        $sections = [];
        $totals = ['added' => 0, 'removed' => 0, 'changed' => 0, 'unchanged' => 0, 'strengthened' => 0, 'weakened' => 0];
        foreach (array_keys(MarketResearchContract::SECTIONS) as $section) {
            $a = $this->index($base['sections'][$section]['findings'] ?? []);
            $b = $this->index($target['sections'][$section]['findings'] ?? []);
            $added = array_values(array_diff(array_keys($b), array_keys($a)));
            $removed = array_values(array_diff(array_keys($a), array_keys($b)));
            $changed = [];
            $unchanged = 0;
            foreach (array_intersect(array_keys($a), array_keys($b)) as $key) {
                $from = $a[$key];
                $to = $b[$key];
                $diff = [];
                foreach (['statement', 'claim_type', 'confidence'] as $field) {
                    if (($from[$field] ?? null) !== ($to[$field] ?? null)) {
                        $diff[] = $field;
                    }
                }
                if (($from['data'] ?? null) != ($to['data'] ?? null)) {
                    $diff[] = 'data';
                }
                if ($diff === []) {
                    $unchanged++;

                    continue;
                }
                $shift = $this->strength((string) ($to['claim_type'] ?? '')) <=> $this->strength((string) ($from['claim_type'] ?? ''));
                if ($shift > 0) {
                    $totals['strengthened']++;
                } elseif ($shift < 0) {
                    $totals['weakened']++;
                }
                $changed[] = [
                    'key' => $key,
                    'fields' => $diff,
                    'evidence' => $shift > 0 ? 'strengthened' : ($shift < 0 ? 'weakened' : 'same'),
                    'from' => array_intersect_key($from, array_flip(['statement', 'claim_type', 'confidence', 'data'])),
                    'to' => array_intersect_key($to, array_flip(['statement', 'claim_type', 'confidence', 'data'])),
                ];
            }
            $totals['added'] += count($added);
            $totals['removed'] += count($removed);
            $totals['changed'] += count($changed);
            $totals['unchanged'] += $unchanged;
            $sections[$section] = [
                'label' => MarketResearchContract::SECTIONS[$section],
                'added' => array_map(static fn (string $k): array => ['key' => $k, 'statement' => $b[$k]['statement'] ?? null, 'claim_type' => $b[$k]['claim_type'] ?? null], $added),
                'removed' => array_map(static fn (string $k): array => ['key' => $k, 'statement' => $a[$k]['statement'] ?? null, 'claim_type' => $a[$k]['claim_type'] ?? null], $removed),
                'changed' => $changed,
                'unchanged' => $unchanged,
            ];
        }

        return [
            'base' => $labels['base'] ?? null,
            'target' => $labels['target'] ?? null,
            'totals' => $totals,
            'has_changes' => $totals['added'] + $totals['removed'] + $totals['changed'] > 0,
            'sections' => $sections,
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function index(mixed $findings): array
    {
        $out = [];
        foreach (is_array($findings) ? $findings : [] as $f) {
            if (is_array($f) && isset($f['key'])) {
                $out[(string) $f['key']] = $f;
            }
        }

        return $out;
    }

    private function strength(string $claim): int
    {
        return match ($claim) {
            'verified_fact' => 3,
            'inference' => 2,
            'assumption' => 1,
            default => 0,
        };
    }
}
