<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\PlanV2;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Native Manager V0.4 (Plan V2, WP8) — website-scoped business assessments written on approval.
 *
 * Append-only with supersede: a new Agent value for a field marks the previous Agent value superseded, it never
 * overwrites. A manual value (source = manual) is never superseded by the Agent — the Agent value is reported as
 * kept_manual. Writing the same value again is a no-op (idempotent on retry / re-approval).
 */
final class PlanV2AssessmentService
{
    public const FIELDS = ['industry', 'product_category', 'semantic_tags', 'relevance', 'search_intent', 'audience', 'priority', 'decision',
        // V0.6 Keyword Foundation: approved Quality Tags (KeywordQualityCode set) and Strategy Direction ids.
        'quality_tags', 'strategy_directions',
        // KF V6 (D-KF-V6, K18): official Keyword Skill Mapping {classification, skill_node_id, catalog_topic_id, industry_zone}.
        'skill_mapping',
        // Keyword Foundation system exclusions. Not a Quality Tag and never Quarantine.
        'system_tags'];

    public const SOURCE_PLAN = 'native_manager_plan';

    public const SOURCE_MANUAL = 'manual';

    private const C = 'omi_seo_ai';

    public static function ready(): bool
    {
        return Schema::connection(self::C)->hasTable('seo_object_assessments');
    }

    /**
     * @param  array<string, mixed>  $fields  field → value (null values skipped)
     * @param  array{plan_ref?: string|null, group_key?: string|null, actor_id?: int|null, data_language?: string|null}  $prov
     * @return array{written: list<string>, unchanged: list<string>, kept_manual: list<string>, skipped: list<string>}
     */
    public function record(int $siteId, string $ref, array $fields, array $prov): array
    {
        $out = ['written' => [], 'unchanged' => [], 'kept_manual' => [], 'skipped' => []];
        if (! self::ready() || preg_match('/^(keyword|topic|article):([1-9]\d*)$/', $ref, $m) !== 1) {
            $out['skipped'] = array_keys($fields);

            return $out;
        }
        [$type, $id] = [$m[1], (int) $m[2]];
        $db = DB::connection(self::C);
        $db->transaction(function () use ($db, $siteId, $type, $id, $fields, $prov, &$out): void {
            $current = [];
            foreach ($db->table('seo_object_assessments')->where('site_id', $siteId)->where('object_type', $type)->where('object_id', $id)
                ->whereNull('superseded_at')->lockForUpdate()->get(['id', 'field', 'value', 'source']) as $row) {
                $current[(string) $row->field][] = $row;
            }
            foreach ($fields as $field => $value) {
                if (! in_array($field, self::FIELDS, true) || $value === null || $value === '' || $value === []) {
                    $out['skipped'][] = (string) $field;

                    continue;
                }
                $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $rows = $current[$field] ?? [];
                if (array_filter($rows, static fn ($r): bool => $r->source === self::SOURCE_MANUAL) !== []) {
                    $out['kept_manual'][] = $field;

                    continue;
                }
                if (array_filter($rows, static fn ($r): bool => $r->value === $json) !== []) {
                    $out['unchanged'][] = $field;

                    continue;
                }
                if ($rows !== []) {
                    $db->table('seo_object_assessments')->whereIn('id', array_map(static fn ($r) => $r->id, $rows))->update(['superseded_at' => now(), 'updated_at' => now()]);
                }
                $db->table('seo_object_assessments')->insert([
                    'site_id' => $siteId, 'object_type' => $type, 'object_id' => $id, 'field' => $field, 'value' => $json,
                    'data_language' => $prov['data_language'] ?? null, 'source' => self::SOURCE_PLAN,
                    'plan_ref' => isset($prov['plan_ref']) ? mb_substr((string) $prov['plan_ref'], 0, 80) : null,
                    'group_key' => isset($prov['group_key']) ? mb_substr((string) $prov['group_key'], 0, 120) : null,
                    'created_by' => $prov['actor_id'] ?? null, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $out['written'][] = $field;
            }
        });

        return $out;
    }

    /**
     * Current (non-superseded) assessments per ref, readable by hydration and future retrieval.
     *
     * @param  list<string>  $refs
     * @return array<string, array<string, array{value: mixed, source: string, plan_ref: string|null, at: string}>>
     */
    public function current(int $siteId, array $refs): array
    {
        if (! self::ready() || $refs === []) {
            return [];
        }
        $byType = [];
        foreach ($refs as $ref) {
            if (preg_match('/^(keyword|topic|article):([1-9]\d*)$/', $ref, $m) === 1) {
                $byType[$m[1]][] = (int) $m[2];
            }
        }
        $out = [];
        foreach ($byType as $type => $ids) {
            foreach (array_chunk($ids, 1000) as $chunk) {
                foreach (DB::connection(self::C)->table('seo_object_assessments')->where('site_id', $siteId)->where('object_type', $type)
                    ->whereIn('object_id', $chunk)->whereNull('superseded_at')->orderBy('id')
                    ->get(['object_id', 'field', 'value', 'source', 'plan_ref', 'created_at']) as $row) {
                    $out[$type.':'.(int) $row->object_id][(string) $row->field] = [
                        'value' => json_decode((string) $row->value, true), 'source' => (string) $row->source,
                        'plan_ref' => $row->plan_ref, 'at' => (string) $row->created_at,
                    ];
                }
            }
        }

        return $out;
    }
}
