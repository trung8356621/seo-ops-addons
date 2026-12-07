<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\PlanV2;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Omnichannel\Addons\ContentProjects\Models\SeoContentQuarantine;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentQuarantineService;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\InternalLinkPoolService;
use Omnichannel\Addons\SearchIntelligence\Models\SeoTopicKeyword;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordGroup\KeywordGroupManualService;
use Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicMcpExclusionService;
use Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicMoveKeywordService;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordWorkspaceMetricCache;
use Throwable;

/**
 * Native Manager V0.4 (Plan V2, WP7 + WP8) — execute one approved Plan V2 group through existing SEO-OPS services.
 *
 * The route comes from the system action registry (Desktop output-v2 ACTIONS[].route), never from the Agent. Every
 * item is revalidated here (website boundary, existence, locks) right before execution; one failing item never
 * stops the others. After an item is applied, its approved assessment (enrichment) is recorded automatically
 * (O6) — except for excluded / quarantined records, which are not enriched. Nothing is deleted or unpublished,
 * no WordPress delivery happens, keyword identities are never merged (O11).
 */
final class PlanV2ApplyService
{
    public const MAX_ITEMS = 100;

    /** route → executor. Routes that are not here are not executable from Plan V2 (capability_required). */
    public const ROUTES = ['enrich_only', 'keyword_exclusion', 'topic_membership', 'keyword_group_membership', 'topic_exclusion', 'quarantine', 'link_pool', 'decision_record'];

    private const ACTION_ROUTES = [
        'keyword.keep' => 'enrich_only', 'keyword.limit' => 'enrich_only', 'keyword.exclude' => 'keyword_exclusion',
        'keyword.assign_topic' => 'topic_membership', 'keyword.assign_group' => 'keyword_group_membership',
        'keyword.new_article' => 'decision_record',
        'topic.keep' => 'enrich_only', 'topic.limit' => 'enrich_only', 'topic.exclude' => 'topic_exclusion',
        'topic.merge_into' => 'decision_record', 'topic.needs_content' => 'decision_record',
        'article.keep' => 'enrich_only', 'article.limit' => 'enrich_only', 'article.quarantine' => 'quarantine',
        'article.quick_fix' => 'decision_record', 'article.rewrite' => 'decision_record', 'article.full_rewrite' => 'decision_record',
        'internal_link.need_inbound' => 'link_pool',
    ];

    private const NOT_ENRICHED = ['keyword_exclusion', 'topic_exclusion', 'quarantine'];

    public function __construct(
        private readonly ContentQuarantineService $quarantine,
        private readonly InternalLinkPoolService $pool,
        private readonly PlanV2AssessmentService $assessments,
    ) {}

    /**
     * @param  array<string, mixed>  $input  {action, plan_ref, group_key, items: [{ref, relevance?, priority?, reason?, proposed?, enrichment?}]}
     * @return array{status: int, body: array<string, mixed>}
     */
    public function apply(int $siteId, ?string $language, array $input, int $actorId): array
    {
        $action = (string) ($input['action'] ?? '');
        $route = self::ACTION_ROUTES[$action] ?? null;
        if ($route === null) {
            return $this->error(422, 'capability_required', "Action {$action} cannot be executed from Plan V2.");
        }
        $items = array_values(array_filter((array) ($input['items'] ?? []), 'is_array'));
        if ($items === []) {
            return $this->error(422, 'items_required', 'Select at least one record.');
        }
        if (count($items) > self::MAX_ITEMS) {
            return $this->error(422, 'too_many_items', 'At most '.self::MAX_ITEMS.' records per request (send the next batch after this one).');
        }
        $prov = [
            'plan_ref' => isset($input['plan_ref']) ? (string) $input['plan_ref'] : null,
            'group_key' => isset($input['group_key']) ? (string) $input['group_key'] : null,
            'actor_id' => $actorId,
            'data_language' => $language,
        ];
        $type = explode('.', $action)[0];
        $results = [];
        $seen = [];
        if ($route === 'link_pool') {
            return $this->linkPool($siteId, $language, $action, $items, $actorId, $prov);
        }
        foreach ($items as $item) {
            $ref = (string) ($item['ref'] ?? '');
            if (isset($seen[$ref])) {
                continue; // idempotent: a ref is applied once per request
            }
            $seen[$ref] = true;
            if (preg_match('/^'.($type === 'internal_link' ? 'article' : $type).':([1-9]\d*)$/', $ref, $m) !== 1) {
                $results[] = ['ref' => $ref, 'state' => 'rejected', 'reason' => 'ref_type_mismatch'];

                continue;
            }
            $id = (int) $m[1];
            try {
                $r = $this->execute($route, $siteId, $language, $id, $item, $actorId, $prov);
            } catch (Throwable $e) {
                report($e);
                $r = ['state' => 'failed', 'reason' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'internal_error'];
            }
            if (in_array($r['state'], ['applied', 'unchanged', 'recorded'], true) && ! in_array($route, self::NOT_ENRICHED, true)) {
                $r['enrichment'] = $this->assessments->record($siteId, $ref, $this->fields($item, $action), $prov);
            } elseif (in_array($route, self::NOT_ENRICHED, true) && in_array($r['state'], ['applied', 'unchanged'], true)) {
                // Excluded records are not enriched (O6); only the decision itself is kept for provenance.
                $r['decision'] = $this->assessments->record($siteId, $ref, ['decision' => $this->decision($item, $action)], $prov);
            }
            $results[] = ['ref' => $ref] + $r;
        }
        if ($route === 'keyword_group_membership') {
            app(KeywordWorkspaceMetricCache::class)->invalidateNamespace($siteId, KeywordWorkspaceMetricCache::GROUPS);
        }
        $counts = array_count_values(array_column($results, 'state'));

        return ['status' => 200, 'body' => [
            'site_ref' => 'site:'.$siteId,
            'action' => $action,
            'route' => $route,
            'plan_ref' => $prov['plan_ref'],
            'group_key' => $prov['group_key'],
            'counts' => $counts,
            'status' => ($counts['failed'] ?? 0) + ($counts['rejected'] ?? 0) === 0 ? 'applied' : ((($counts['applied'] ?? 0) + ($counts['unchanged'] ?? 0) + ($counts['recorded'] ?? 0)) > 0 ? 'partially_applied' : 'failed'),
            'results' => $results,
        ]];
    }

    /** @return array{state: string, reason?: string, detail?: array<string, mixed>} */
    private function execute(string $route, int $siteId, ?string $language, int $id, array $item, int $actorId, array $prov): array
    {
        $db = DB::connection('omi_seo_ai');
        $proposed = is_array($item['proposed'] ?? null) ? $item['proposed'] : [];

        switch ($route) {
            case 'enrich_only':
            case 'decision_record':
                if (! $this->exists($siteId, $item['ref'])) {
                    return ['state' => 'rejected', 'reason' => 'not_found_in_website'];
                }

                return ['state' => 'recorded'];

            case 'keyword_exclusion':
                if (! $db->table('keywords')->where('id', $id)->exists()) {
                    return ['state' => 'rejected', 'reason' => 'keyword_not_found'];
                }
                $dup = (string) ($proposed['duplicate_of'] ?? '');
                $reason = mb_substr(trim((string) ($item['reason'] ?? '')), 0, 900);
                if ($dup !== '') {
                    $reason = mb_substr('Trùng với '.$dup.'. '.$reason, 0, 1000);
                }
                $was = $db->table('seo_content_quarantines')->where('site_id', $siteId)->where('object_type', 'keyword')->where('object_id', $id)->exists();
                // Website-scoped (seo_content_quarantines is per website + object); keyword identity, relationships and
                // history are untouched and the exclusion is restorable from Quarantine (O2).
                $this->quarantine->quarantine($siteId, SeoContentQuarantine::TYPE_KEYWORD, [$id], $reason !== '' ? $reason : null, $actorId, SeoContentQuarantine::SOURCE_NATIVE_PLAN);

                return ['state' => $was ? 'unchanged' : 'applied', 'detail' => ['storage' => 'seo_content_quarantines', 'duplicate_of' => $dup !== '' ? $dup : null]];

            case 'quarantine':
                if (! $db->table('articles')->where('id', $id)->where('site_id', $siteId)->whereNull('deleted_at')->exists()) {
                    return ['state' => 'rejected', 'reason' => 'article_not_in_website'];
                }
                $was = $db->table('seo_content_quarantines')->where('site_id', $siteId)->where('object_type', 'article')->where('object_id', $id)->exists();
                $this->quarantine->quarantine($siteId, SeoContentQuarantine::TYPE_ARTICLE, [$id], mb_substr(trim((string) ($item['reason'] ?? '')), 0, 1000) ?: null, $actorId, SeoContentQuarantine::SOURCE_NATIVE_PLAN);

                return ['state' => $was ? 'unchanged' : 'applied'];

            case 'topic_membership':
                if (preg_match('/^topic:([1-9]\d*)$/', (string) ($proposed['topic_ref'] ?? ''), $t) !== 1) {
                    return ['state' => 'rejected', 'reason' => 'topic_ref_required'];
                }
                $to = (int) $t[1];
                $current = $db->table('seo_topic_keywords')->where('site_id', $siteId)->where('keyword_id', $id)->value('topic_id');
                if ((int) $current === $to) {
                    return ['state' => 'unchanged'];
                }
                // TopicMoveKeywordService had no production caller and takes no lock: serialize concurrent moves of
                // the same keyword (row lock on its membership) and keep the move + DNA rebuild atomic.
                $res = $db->transaction(function () use ($siteId, $id, $to): array {
                    SeoTopicKeyword::query()->where('site_id', $siteId)->where('keyword_id', $id)->lockForUpdate()->first();

                    return app(TopicMoveKeywordService::class)->move($siteId, $id, $to);
                });

                return $res['ok'] ? ['state' => 'applied', 'detail' => ['from' => $current ? 'topic:'.(int) $current : null, 'to' => 'topic:'.$to]] : ['state' => 'rejected', 'reason' => (string) $res['error']];

            case 'keyword_group_membership':
                if (preg_match('/^keyword_group:([1-9]\d*)$/', (string) ($proposed['group_ref'] ?? ''), $g) !== 1) {
                    return ['state' => 'rejected', 'reason' => 'group_ref_required'];
                }
                $groupId = (int) $g[1];
                $current = $db->table('seo_keyword_group_keywords')->where('site_id', $siteId)->where('keyword_id', $id)->value('group_id');
                if ((int) $current === $groupId) {
                    return ['state' => 'unchanged'];
                }
                if ($db->table('seo_keyword_groups')->where('site_id', $siteId)->where('id', $groupId)->where('is_locked', true)->exists()) {
                    return ['state' => 'rejected', 'reason' => 'target_group_locked'];
                }
                if ($current && $db->table('seo_keyword_groups')->where('site_id', $siteId)->where('id', $current)->where('is_locked', true)->exists()) {
                    return ['state' => 'rejected', 'reason' => 'source_group_locked'];
                }
                app(KeywordGroupManualService::class)->assignKeyword($siteId, $id, $groupId);

                return ['state' => 'applied', 'detail' => ['from' => $current ? 'keyword_group:'.(int) $current : null, 'to' => 'keyword_group:'.$groupId]];

            case 'topic_exclusion':
                $svc = app(TopicMcpExclusionService::class);
                if ($svc->isExcluded($siteId, $id)) {
                    return ['state' => 'unchanged'];
                }
                $svc->exclude($siteId, $id);

                return ['state' => 'applied'];

        }

        return ['state' => 'rejected', 'reason' => 'capability_required'];
    }

    /**
     * Link Pool: one replenish call for the whole selection (InternalLinkPoolService revalidates eligibility —
     * same website, published, still 0 inbound sources, not already waiting/matched).
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function linkPool(int $siteId, ?string $language, string $action, array $items, int $actorId, array $prov): array
    {
        $entries = [];
        foreach ($items as $item) {
            $proposed = is_array($item['proposed'] ?? null) ? $item['proposed'] : [];
            $entries[] = ['ref' => (string) ($item['ref'] ?? ''), 'reason' => (string) ($item['reason'] ?? ''), 'anchor_hint' => (string) ($proposed['anchor_hint'] ?? '')];
        }
        $r = $this->pool->replenish($siteId, $language, $entries, $actorId);
        $skipped = [];
        foreach (($r['body']['skipped'] ?? []) as $s) {
            $skipped['article:'.(int) $s['article_id']] = (string) $s['reason'];
        }
        $results = [];
        foreach ($entries as $e) {
            $results[] = isset($skipped[$e['ref']]) ? ['ref' => $e['ref'], 'state' => 'rejected', 'reason' => $skipped[$e['ref']]] : ['ref' => $e['ref'], 'state' => 'applied'];
        }
        $counts = array_count_values(array_column($results, 'state'));

        return ['status' => 200, 'body' => ['site_ref' => 'site:'.$siteId, 'action' => $action, 'route' => 'link_pool', 'plan_ref' => $prov['plan_ref'], 'group_key' => $prov['group_key'],
            'counts' => $counts, 'status' => ($counts['rejected'] ?? 0) === 0 ? 'applied' : (($counts['applied'] ?? 0) > 0 ? 'partially_applied' : 'failed'),
            'batch_ref' => $r['body']['batch_ref'] ?? null, 'results' => $results]];
    }

    private function exists(int $siteId, string $ref): bool
    {
        $db = DB::connection('omi_seo_ai');
        [$type, $id] = explode(':', $ref) + [null, 0];

        return match ($type) {
            'keyword' => $db->table('keywords')->where('id', (int) $id)->exists(),
            'topic' => $db->table('seo_topics')->where('site_id', $siteId)->where('id', (int) $id)->exists(),
            'article' => $db->table('articles')->where('site_id', $siteId)->where('id', (int) $id)->whereNull('deleted_at')->exists(),
            default => false,
        };
    }

    /** @return array<string, mixed> */
    private function fields(array $item, string $action): array
    {
        $e = is_array($item['enrichment'] ?? null) ? $item['enrichment'] : [];
        $tags = array_values(array_filter(array_map(static fn ($t): string => mb_substr(trim((string) $t), 0, 60), (array) ($e['semantic_tags'] ?? []))));

        return [
            'relevance' => isset($item['relevance']) ? (string) $item['relevance'] : null,
            'priority' => isset($item['priority']) && is_numeric($item['priority']) ? max(1, min(5, (int) $item['priority'])) : null,
            'industry' => isset($e['industry']) ? mb_substr(trim((string) $e['industry']), 0, 120) : null,
            'product_category' => isset($e['product_category']) ? mb_substr(trim((string) $e['product_category']), 0, 120) : null,
            'semantic_tags' => $tags !== [] ? array_slice($tags, 0, 8) : null,
            'search_intent' => isset($e['search_intent']) ? (string) $e['search_intent'] : null,
            'audience' => isset($e['audience']) ? mb_substr(trim((string) $e['audience']), 0, 120) : null,
            'decision' => $this->decision($item, $action),
        ];
    }

    /** @return array<string, mixed> */
    private function decision(array $item, string $action): array
    {
        return array_filter([
            'action' => $action,
            'reason' => isset($item['reason']) ? mb_substr(trim((string) $item['reason']), 0, 600) : null,
            'proposed' => is_array($item['proposed'] ?? null) && $item['proposed'] !== [] ? $item['proposed'] : null,
            'approved_at' => now()->toIso8601String(),
        ], static fn ($v) => $v !== null);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function error(int $status, string $code, string $message): array
    {
        return ['status' => $status, 'body' => ['error' => ['code' => $code, 'message' => $message]]];
    }
}
