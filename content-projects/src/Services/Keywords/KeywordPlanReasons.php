<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Keywords;

use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Services\Foundation\MasterStrategyService;

/**
 * Why a keyword was taken out of a content plan, and how long that lasts.
 *
 *  - period:       not for this period. Free again when the plan ends (also every removal without a reason, so everything
 *                  removed before reasons existed).
 *  - duplicate:    the website has an article for it. Out of new articles while that article stands as it did; the
 *                  article itself can still be rewritten.
 *  - off_strategy: does not serve the strategy. Looked at again when the topics that concern it change.
 *  - junk, block:  Quarantine (the one persistent store): junk leaves the inventory work, a block is the Manager's own
 *                  and stays until reopened.
 *
 * Every decision is added to the item, none is changed or removed: the history can be read back.
 */
final class KeywordPlanReasons
{
    public const PERIOD = 'period';

    public const DUPLICATE = 'duplicate';

    public const OFF_STRATEGY = 'off_strategy';

    public const JUNK = 'junk';

    public const BLOCK = 'block';

    public const CODES = [self::PERIOD, self::DUPLICATE, self::OFF_STRATEGY, self::JUNK, self::BLOCK];

    /** What the Agent may say when it skips an idea. */
    public const AGENT_CODES = [self::PERIOD, self::DUPLICATE, self::OFF_STRATEGY];

    private const C = 'omi_seo_ai';

    private const KEY = 'plan_decisions';

    public function __construct(private readonly MasterStrategyService $strategies, private readonly KeywordStrategyReader $reader) {}

    /**
     * The item's evidence with one more decision. A duplicate without an article of this website that still exists is
     * not proven, so it lasts for the period only.
     *
     * @param  array{code?: ?string, article_id?: ?int, note?: ?string}|null  $reason
     * @return array<string, mixed>
     */
    public function added(SeoContentPlanItem $item, ?array $reason, string $by, ?int $actorId): array
    {
        $code = in_array($reason['code'] ?? null, self::CODES, true) ? $reason['code'] : self::PERIOD;
        $entry = ['decision' => 'excluded', 'code' => $code, 'by' => $by, 'actor_id' => $actorId, 'at' => now()->toIso8601String()];
        if ($code === self::DUPLICATE) {
            $article = $this->articles([(int) ($reason['article_id'] ?? 0)], (int) $item->site_id)[(int) ($reason['article_id'] ?? 0)] ?? null;
            $entry = $article === null ? ['code' => self::PERIOD, 'asked' => self::DUPLICATE] + $entry : $entry + ['article' => $article];
        }
        if ($code === self::OFF_STRATEGY) {
            $entry['strategy_version'] = $this->strategies->active((int) $item->site_id)['version'] ?? null;
        }
        $note = trim((string) ($reason['note'] ?? ''));

        return $this->append($item, $entry + ($note !== '' ? ['note' => mb_substr($note, 0, 500)] : []));
    }

    /** @return array<string, mixed> */
    public function reopened(SeoContentPlanItem $item, ?int $actorId): array
    {
        return $this->append($item, ['decision' => 'included', 'by' => 'manager', 'actor_id' => $actorId, 'at' => now()->toIso8601String()]);
    }

    /**
     * Keywords an earlier removal still keeps out of new articles.
     *
     * @param  array<int, array<string, mixed>>  $facts  keyword id => what KeywordStrategyReader says now
     * @return array<int, array{code: string, evidence: string}>
     */
    public function holding(int $siteId, array $facts): array
    {
        $last = $this->last($siteId, array_keys($facts));
        $articles = $this->articles(array_map(static fn (array $d): int => (int) ($d['article']['id'] ?? 0), $last), $siteId);
        $topics = null;
        $since = [];
        $out = [];
        foreach ($last as $id => $d) {
            if ($d['code'] === self::DUPLICATE) {
                $now = $articles[(int) ($d['article']['id'] ?? 0)] ?? null;
                if ($now !== null && $now === $d['article']) {
                    $out[$id] = ['code' => 'plan_duplicate', 'evidence' => 'Đã loại khỏi kế hoạch vì trùng bài #'.$now['id'].' "'.$now['title'].'"'];
                }
            } elseif ($d['code'] === self::OFF_STRATEGY) {
                $version = (int) ($d['strategy_version'] ?? 0);
                $topics ??= (array) ($this->strategies->active($siteId)['body']['directions'] ?? []);
                $since[$version] ??= $this->reader->difference($siteId, $version, $topics);
                $change = $since[$version];
                $tied = ! in_array($facts[$id]['basis'] ?? null, [null, 'group'], true);
                $group = $facts[$id]['group'] ?? null;
                // Without a group nobody can say the change does not concern it: a person looks again.
                if ($change === null || ! ($change->touches($group) || (! $change->none() && ($tied || $group === null)))) {
                    $out[$id] = ['code' => 'plan_off_strategy', 'evidence' => 'Đã loại khỏi kế hoạch vì ngoài chiến lược v'.$version];
                }
            }
        }

        return $out;
    }

    /**
     * What plans decided about a keyword, newest first. Removals from before reasons existed are shown as they were.
     *
     * @return list<array<string, mixed>>
     */
    public function history(int $siteId, int $keywordId): array
    {
        $out = [];
        foreach (DB::connection(self::C)->table('seo_content_plan_items as i')->join('seo_content_plans as p', 'p.id', '=', 'i.plan_id')->where('i.site_id', $siteId)->where('i.object_type', 'keyword')
            ->where('i.object_id', $keywordId)->orderByDesc('i.id')->limit(50)->get(['i.state', 'i.evidence', 'i.proposal', 'i.updated_at', 'i.task_id', 'p.plan_ref', 'p.title', 'p.status']) as $row) {
            $idea = json_decode((string) $row->proposal, true) ?: [];
            $out[] = ['plan_ref' => (string) $row->plan_ref, 'plan' => $row->title, 'plan_status' => (string) $row->status, 'state' => (string) $row->state, 'at' => (string) $row->updated_at,
                'reason' => $idea['reason'] ?? null, 'agent_skipped' => ($idea['recommendation'] ?? null) === 'skip', 'task_id' => $row->task_id !== null ? (int) $row->task_id : null, 'decisions' => self::decisions($row->evidence)];
        }

        return $out;
    }

    /**
     * The last decision of the last plan that had the keyword; only the ones that can outlast a plan.
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function last(int $siteId, array $ids): array
    {
        $wanted = array_fill_keys($ids, true);
        $out = [];
        // Few rows per website: read by website, filtered here, instead of a long list of ids in the query.
        foreach (DB::connection(self::C)->table('seo_content_plan_items')->where('site_id', $siteId)->where('object_type', 'keyword')->where('kind', SeoContentPlanItem::KIND_NEW)
            ->orderBy('id')->get(['object_id', 'state', 'evidence']) as $row) {
            $id = (int) $row->object_id;
            if (! isset($wanted[$id])) {
                continue;
            }
            unset($out[$id]);
            $end = $row->state === SeoContentPlanItem::STATE_EXCLUDED ? self::latest($row->evidence) : null;
            if (in_array($end['code'] ?? null, [self::DUPLICATE, self::OFF_STRATEGY], true) && $end['decision'] === 'excluded') {
                $out[$id] = $end;
            }
        }

        return $out;
    }

    /** @return ?array<string, mixed> the last decision about an item, if a reason was kept */
    public static function latest(mixed $evidence): ?array
    {
        $list = self::decisions($evidence);

        return $list === [] ? null : $list[count($list) - 1];
    }

    /** @return list<array<string, mixed>> */
    private static function decisions(mixed $evidence): array
    {
        $evidence = is_string($evidence) ? json_decode($evidence, true) : $evidence;

        return is_array($evidence) && is_array($evidence[self::KEY] ?? null) ? array_values($evidence[self::KEY]) : [];
    }

    /** @param array<string, mixed> $entry @return array<string, mixed> */
    private function append(SeoContentPlanItem $item, array $entry): array
    {
        return [self::KEY => [...self::decisions($item->evidence), $entry]] + (array) ($item->evidence ?? []);
    }

    /** @param array<int, int> $ids @return array<int, array{id: int, title: string, focus: ?string}> articles that still exist */
    private function articles(array $ids, int $siteId): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }
        $focus = [];
        foreach (DB::connection(self::C)->table('article_meta')->whereIn('article_id', $ids)->where('meta_key', 'seo_focus_keyword')->get(['article_id', 'meta_value']) as $m) {
            $focus[(int) $m->article_id] = trim((string) $m->meta_value);
        }
        $out = [];
        foreach (DB::connection(self::C)->table('articles')->where('site_id', $siteId)->whereIn('id', $ids)->whereNull('deleted_at')->whereNotIn('status', ['trash', 'trashed', 'deleted'])->get(['id', 'title']) as $a) {
            $out[(int) $a->id] = ['id' => (int) $a->id, 'title' => (string) $a->title, 'focus' => ($focus[(int) $a->id] ?? '') !== '' ? $focus[(int) $a->id] : null];
        }

        return $out;
    }
}
