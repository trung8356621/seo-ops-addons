<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentPlanning;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Omnichannel\Addons\Content\Services\ArticleInboundLinkGraphService;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoContentQuarantine;
use Omnichannel\Addons\ContentProjects\Models\SeoInternalLinkRequirement;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;

/**
 * Internal Link Pool — website-scoped requirements "this article needs inbound internal links".
 *
 * Evidence: distinct same-site source articles from the link map (ArticleInboundLinkGraphService, which also resolves
 * URL-only rows). When the website has no link graph the pool refuses to propose targets: unresolved data is never
 * presented as orphan evidence. 100 is the replenishment BATCH size, not a capacity: every explicit replenishment
 * adds up to 100 NEW requirements on top of what is waiting. No cron, no background refill.
 *
 * Lifecycle: waiting → matched (bound to one Idea / task; Embed Link written into its generation input)
 *            → fulfilled (the generated article really contains the link). A failed or link-less generation returns
 *            the requirement to waiting; it is never marked fulfilled.
 */
final class InternalLinkPoolService
{
    public const BATCH_SIZE = 100;

    public const MAX_LINKS_PER_ITEM = 5;

    /** Distinct inbound sources below which a target "genuinely needs" inbound links. */
    public const NEED_THRESHOLD = 1;

    public function __construct(
        private readonly ContentQuarantineService $quarantine,
        private readonly ArticleInboundLinkGraphService $graph,
        private readonly ?InternalLinkTargetService $targets = null,
    ) {}

    /** Requirements made for one Idea (not by a replenishment); they leave the pool when the Idea drops the link. */
    private const IDEA_BATCH = 'idea';

    /**
     * Deterministic eligible targets for the Agent to judge (it selects up to BATCH_SIZE of them).
     *
     * @return array{status: string, reason?: string, candidates: list<array<string, mixed>>, scanned: int}
     */
    public function candidates(int $siteId, ?string $language, int $limit = 300): array
    {
        $q = DB::connection('omi_seo_ai')->table('articles as a')
            ->join('article_meta as m', static function ($j): void {
                $j->on('m.article_id', '=', 'a.id')->where('m.meta_key', '=', 'wp_permalink');
            })
            ->where('a.site_id', $siteId)->whereIn('a.status', SeoArticle::PUBLISHED_STATUSES)
            ->where('m.meta_value', '!=', '')
            ->whereNotIn('a.id', $this->activeTargetIds($siteId))
            ->whereNotIn('a.id', $this->quarantine->idSubquery($siteId, SeoContentQuarantine::TYPE_ARTICLE));
        if (Schema::connection('omi_seo_ai')->hasColumn('articles', 'deleted_at')) {
            $q->whereNull('a.deleted_at');
        }
        if ($language !== null && $language !== '' && $language !== 'all') {
            $q->where('a.language', $language);
        }
        $rows = $q->orderBy('a.id')->get(['a.id', 'a.title', 'm.meta_value as url']);
        if ($rows->isEmpty()) {
            return ['status' => 'ok', 'candidates' => [], 'scanned' => 0];
        }
        $counts = $this->graph->distinctSourceCounts($siteId, $rows->pluck('id')->map(static fn ($v): int => (int) $v)->all());
        if ($counts['available'] !== true) {
            return ['status' => 'link_map_unavailable', 'reason' => 'This website has no synced internal link map; inbound needs cannot be confirmed.', 'candidates' => [], 'scanned' => $rows->count()];
        }
        $focus = DB::connection('omi_seo_ai')->table('article_meta')->whereIn('article_id', $rows->pluck('id')->all())->where('meta_key', 'seo_focus_keyword')->pluck('meta_value', 'article_id')->all();
        $out = [];
        foreach ($rows as $r) {
            $inbound = (int) ($counts['counts'][(int) $r->id] ?? 0);
            if ($inbound >= self::NEED_THRESHOLD) {
                continue;
            }
            $out[] = [
                'ref' => 'article:'.(int) $r->id,
                'article_id' => (int) $r->id,
                'title' => (string) $r->title,
                'url' => (string) $r->url,
                'focus_keyword' => isset($focus[$r->id]) ? (string) $focus[$r->id] : null,
                'inbound_sources' => $inbound,
            ];
            if (count($out) >= max(1, min(1000, $limit))) {
                break;
            }
        }

        return ['status' => 'ok', 'candidates' => $out, 'scanned' => $rows->count()];
    }

    /**
     * Explicit replenishment: adds up to BATCH_SIZE new requirements chosen by the Agent. Each entry is re-validated
     * (same website, published, still without inbound sources, not already waiting/matched).
     *
     * @param  list<array<string, mixed>>  $entries
     * @return array{status: int, body: array<string, mixed>}
     */
    public function replenish(int $siteId, ?string $language, array $entries, int $actorId): array
    {
        $entries = array_slice(array_values(array_filter($entries, 'is_array')), 0, self::BATCH_SIZE);
        $eligible = [];
        foreach ($this->candidates($siteId, $language, 5000)['candidates'] as $c) {
            $eligible[(int) $c['article_id']] = $c;
        }
        $batch = 'lp_'.Str::lower(Str::ulid()->toBase32());
        $added = 0;
        $skipped = [];
        foreach ($entries as $e) {
            $id = (int) preg_replace('/^article:/', '', (string) ($e['article_id'] ?? $e['ref'] ?? ''));
            $c = $eligible[$id] ?? null;
            if ($c === null) {
                $skipped[] = ['article_id' => $id, 'reason' => 'not_eligible_or_duplicate'];
                continue;
            }
            try {
                SeoInternalLinkRequirement::query()->create([
                    'site_id' => $siteId,
                    'language' => $language !== null && $language !== 'all' ? $language : null,
                    'target_article_id' => $id,
                    'target_url' => mb_substr((string) $c['url'], 0, 2000),
                    'active_key' => SeoInternalLinkRequirement::activeKey($siteId, $id),
                    'status' => SeoInternalLinkRequirement::STATUS_WAITING,
                    'reason' => mb_substr(trim((string) ($e['reason'] ?? '')), 0, 1000) ?: null,
                    'evidence' => ['inbound_sources' => (int) $c['inbound_sources'], 'checked_at' => now()->toIso8601String(), 'source' => 'seo_link_maps'],
                    'anchor_hint' => mb_substr(trim((string) ($e['anchor_hint'] ?? $c['focus_keyword'] ?? '')), 0, 200) ?: null,
                    'batch_ref' => $batch,
                    'created_by' => $actorId,
                ]);
                unset($eligible[$id]);
                $added++;
            } catch (QueryException) {
                $skipped[] = ['article_id' => $id, 'reason' => 'duplicate'];
            }
        }

        return ['status' => 200, 'body' => ['batch_ref' => $batch, 'added' => $added, 'skipped' => $skipped, 'pool' => $this->counts($siteId)]];
    }

    /** @return array{waiting: int, matched: int, fulfilled: int} */
    public function counts(int $siteId): array
    {
        $rows = SeoInternalLinkRequirement::query()->where('site_id', $siteId)->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status')->all();

        return [
            'waiting' => (int) ($rows[SeoInternalLinkRequirement::STATUS_WAITING] ?? 0),
            'matched' => (int) ($rows[SeoInternalLinkRequirement::STATUS_MATCHED] ?? 0),
            'fulfilled' => (int) ($rows[SeoInternalLinkRequirement::STATUS_FULFILLED] ?? 0),
        ];
    }

    /**
     * @return array{counts: array<string, int>, items: list<array<string, mixed>>}
     */
    public function list(int $siteId, ?string $status = null, int $limit = 500): array
    {
        $q = SeoInternalLinkRequirement::query()->where('site_id', $siteId)->orderBy('id')->limit(max(1, min(2000, $limit)));
        if ($status !== null && $status !== '') {
            $q->where('status', $status);
        } else {
            $q->where('status', '!=', SeoInternalLinkRequirement::STATUS_DROPPED);
        }
        $titles = [];
        $rows = $q->get();
        if ($rows->isNotEmpty()) {
            $titles = DB::connection('omi_seo_ai')->table('articles')->whereIn('id', $rows->pluck('target_article_id')->all())->pluck('title', 'id')->all();
        }

        return ['counts' => $this->counts($siteId), 'items' => $rows->map(static fn (SeoInternalLinkRequirement $r): array => [
            'id' => (int) $r->id,
            'target_ref' => 'article:'.$r->target_article_id,
            'target_title' => $titles[$r->target_article_id] ?? null,
            'target_url' => $r->target_url,
            'status' => $r->status,
            'reason' => $r->reason,
            'anchor_hint' => $r->anchor_hint,
            'evidence' => $r->evidence,
            'match_source' => $r->match_source,
            'matched_item' => $r->matched_plan_item_id,
            'matched_task_id' => $r->matched_task_id,
            'matched_at' => $r->matched_at?->toIso8601String(),
            'fulfilled_at' => $r->fulfilled_at?->toIso8601String(),
            'batch_ref' => $r->batch_ref,
        ])->all()];
    }

    /**
     * Agent Plan matching (Step 2 / Publish screen). Only waiting requirements of the same website; one
     * requirement → one Idea; no self links; no duplicate target URL per Idea. Unmatched requirements stay waiting.
     *
     * @param  list<array<string, mixed>>  $matches  {item_ref, requirement_id, anchor}
     * @return array{status: int, body: array<string, mixed>}
     */
    public function matchPlan(SeoContentPlan $plan, array $matches): array
    {
        if (! in_array($plan->status, [SeoContentPlan::STATUS_IDEAS, SeoContentPlan::STATUS_CANDIDATES], true)) {
            return ['status' => 409, 'body' => ['error' => ['code' => 'plan_not_editable', 'message' => 'Links are matched before Publish.']]];
        }
        $applied = 0;
        $rejected = [];
        DB::connection('omi_seo_ai')->transaction(function () use ($plan, $matches, &$applied, &$rejected): void {
            foreach (array_slice($matches, 0, 500) as $m) {
                $ref = (string) ($m['item_ref'] ?? '');
                $rid = (int) ($m['requirement_id'] ?? 0);
                if (preg_match('/^(article|keyword):(\d+)$/', $ref, $mm) !== 1) {
                    $rejected[] = ['item_ref' => $ref, 'requirement_id' => $rid, 'reason' => 'invalid_item_ref'];
                    continue;
                }
                $item = SeoContentPlanItem::query()->where('plan_id', $plan->id)->where('object_type', $mm[1])->where('object_id', (int) $mm[2])->lockForUpdate()->first();
                $req = SeoInternalLinkRequirement::query()->whereKey($rid)->lockForUpdate()->first();
                $reason = $this->rejectReason($req, (int) ($item?->site_id ?? $plan->site_id), $item instanceof SeoContentPlanItem && $item->state === SeoContentPlanItem::STATE_IDEA, $item?->embed_links ?? [], $item?->object_type === 'article' ? (int) $item->object_id : 0);
                if ($reason !== null) {
                    $rejected[] = ['item_ref' => $ref, 'requirement_id' => $rid, 'reason' => $reason];
                    continue;
                }
                $item->forceFill(['embed_links' => $this->appendLink($item->embed_links ?? [], $req, (string) ($m['anchor'] ?? ''))])->save();
                $req->forceFill(['status' => SeoInternalLinkRequirement::STATUS_MATCHED, 'matched_plan_item_id' => $item->id, 'match_source' => 'agent_plan', 'matched_at' => now()])->save();
                $applied++;
            }
        });

        return ['status' => 200, 'body' => ['matched' => $applied, 'rejected' => $rejected, 'pool' => $this->counts((int) $plan->site_id)]];
    }

    /**
     * The internal links of one Idea, replaced as a whole. The Agent and the Owner only name the target article and
     * the anchor; the address comes from the published page. Rejected: another website, not published, the article
     * itself, the same page twice, more than MAX_LINKS_PER_ITEM. A page already promised to another Idea is refused
     * for the Agent (links are spread) and allowed for the Owner.
     *
     * @param  list<array<string, mixed>>  $links  {article_id, anchor}
     * @return array{links: list<array<string, mixed>>, rejected: list<array<string, mixed>>}
     */
    public function setItemLinks(SeoContentPlanItem $item, array $links, bool $byOwner, ?int $actorId = null): array
    {
        $siteId = (int) $item->site_id;
        $want = [];
        foreach (array_slice(array_values(array_filter($links, 'is_array')), 0, 20) as $l) {
            $want[] = [(int) preg_replace('/^article:/', '', (string) ($l['article_id'] ?? '')), self::anchorText((string) ($l['anchor'] ?? ''))];
        }
        $pages = $want === [] ? [] : $this->targets()->pages($siteId, array_column($want, 0));
        $self = $item->object_type === 'article' ? (int) $item->object_id : 0;
        $own = self::plain(InternalLinkTargetService::phrase($item));
        $rejected = [];
        $out = [];
        DB::connection('omi_seo_ai')->transaction(function () use ($item, $siteId, $want, $pages, $self, $own, $byOwner, $actorId, &$rejected, &$out): void {
            SeoContentPlanItem::query()->whereKey($item->id)->lockForUpdate()->first();
            $mine = SeoInternalLinkRequirement::query()->where('matched_plan_item_id', $item->id)->where('status', SeoInternalLinkRequirement::STATUS_MATCHED)->get()->keyBy('target_article_id');
            $anchors = [];
            foreach ($want as [$id, $anchor]) {
                $page = $pages[$id] ?? null;
                $reason = match (true) {
                    $page === null => 'target_not_available',
                    $id === $self => 'self_link',
                    isset($out[$id]) => 'duplicate_target_url',
                    count($out) >= self::MAX_LINKS_PER_ITEM => 'too_many_links',
                    default => null,
                };
                if ($reason === null && ! $mine->has($id)) {
                    $req = $this->claim($siteId, $id, $page, $item, $byOwner, $actorId);
                    if ($req instanceof SeoInternalLinkRequirement) {
                        $mine->put($id, $req);
                    } elseif (! $byOwner) {
                        $reason = 'target_used_by_another_idea';
                    }
                }
                if ($reason !== null) {
                    $rejected[] = ['article_id' => $id, 'reason' => $reason];
                    continue;
                }
                // The anchor names the linked page: never this article's own keyword, never the same words twice.
                foreach ([$anchor, self::anchorText((string) $page['focus_keyword']), self::anchorText((string) $page['title'])] as $text) {
                    $key = self::plain($text);
                    if ($key !== '' && ($byOwner || $key !== $own) && ! isset($anchors[$key])) {
                        break;
                    }
                }
                $anchors[self::plain($text)] = true;
                $out[$id] = ['requirement_id' => $mine->get($id)?->id, 'target_ref' => 'article:'.$id, 'target_article_id' => $id, 'target_url' => $page['url'], 'target_title' => mb_substr($page['title'], 0, 300), 'anchor' => $text];
            }
            foreach ($mine as $id => $req) {
                if (! isset($out[$id])) {
                    $this->release($req);
                }
            }
            $item->forceFill(['embed_links' => $out === [] ? null : array_values($out)])->save();
        });

        return ['links' => array_values($out), 'rejected' => $rejected];
    }

    /** Takes the page's requirement for this Idea, or makes one. Null when another Idea or task holds it. */
    private function claim(int $siteId, int $articleId, array $page, SeoContentPlanItem $item, bool $byOwner, ?int $actorId): ?SeoInternalLinkRequirement
    {
        $key = SeoInternalLinkRequirement::activeKey($siteId, $articleId);
        $match = ['status' => SeoInternalLinkRequirement::STATUS_MATCHED, 'matched_plan_item_id' => $item->id, 'match_source' => $byOwner ? 'owner' : 'agent_plan', 'matched_at' => now()];
        $req = SeoInternalLinkRequirement::query()->where('active_key', $key)->lockForUpdate()->first();
        if (! $req instanceof SeoInternalLinkRequirement) {
            try {
                return DB::connection('omi_seo_ai')->transaction(static fn () => SeoInternalLinkRequirement::query()->create($match + [
                    'site_id' => $siteId, 'target_article_id' => $articleId, 'target_url' => mb_substr($page['url'], 0, 2000), 'active_key' => $key,
                    'anchor_hint' => mb_substr($page['focus_keyword'], 0, 200) ?: null, 'batch_ref' => self::IDEA_BATCH, 'created_by' => $actorId,
                    'evidence' => ['source' => 'content_idea', 'checked_at' => now()->toIso8601String()],
                ]));
            } catch (QueryException) {
                return null; // taken a moment ago
            }
        }
        if ($req->status !== SeoInternalLinkRequirement::STATUS_WAITING) {
            return null;
        }
        $req->forceFill($match + ['target_url' => mb_substr($page['url'], 0, 2000)])->save();

        return $req;
    }

    /** Links of Ideas that leave the plan (excluded, quarantined, cancelled) go back to the pool. */
    public function releaseItems(array $itemIds): void
    {
        foreach (SeoInternalLinkRequirement::query()->whereIn('matched_plan_item_id', $itemIds)->where('status', SeoInternalLinkRequirement::STATUS_MATCHED)->whereNull('matched_task_id')->get() as $req) {
            $this->release($req);
        }
        SeoContentPlanItem::query()->whereIn('id', $itemIds)->update(['embed_links' => null]);
    }

    private function targets(): InternalLinkTargetService
    {
        return $this->targets ?? app(InternalLinkTargetService::class);
    }

    private static function anchorText(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags($text)), " \t\n\r\"'.,;:");

        return preg_match('#https?://|www\.#i', $text) === 1 ? '' : mb_substr($text, 0, 120);
    }

    private static function plain(string $text): string
    {
        return Str::lower(Str::ascii(trim($text)));
    }

    /**
     * Manual Plan matching at Publish: shared-Draft items (not generated yet) of the same website.
     *
     * @param  list<array<string, mixed>>  $matches  {task_id, requirement_id, anchor}
     * @return array{status: int, body: array<string, mixed>}
     */
    public function matchTasks(int $siteId, array $matches): array
    {
        $applied = 0;
        $rejected = [];
        DB::connection('omi_seo_ai')->transaction(function () use ($siteId, $matches, &$applied, &$rejected): void {
            foreach (array_slice($matches, 0, 500) as $m) {
                $tid = (int) ($m['task_id'] ?? 0);
                $rid = (int) ($m['requirement_id'] ?? 0);
                $task = SeoProjectTask::query()->whereKey($tid)->lockForUpdate()->first();
                $ok = $task instanceof SeoProjectTask && (int) $task->site_id === $siteId && $this->isUngeneratedDraftTask($task);
                $req = SeoInternalLinkRequirement::query()->whereKey($rid)->lockForUpdate()->first();
                // B-60: Improve tasks keep the existing article body as their writing input (canonical stamp() skips
                // them), so Embed Links would never reach the generator. Reject instead of storing an unusable link.
                $reason = $ok && SeoProjectTask::normalizeType((string) $task->type) === SeoProjectTask::TYPE_IMPROVE
                    ? 'improve_task_not_supported'
                    : $this->rejectReason($req, $siteId, $ok, $task?->embed_links ?? [], (int) ($task?->article_id ?? 0));
                if ($reason !== null) {
                    $rejected[] = ['task_id' => $tid, 'requirement_id' => $rid, 'reason' => $reason];
                    continue;
                }
                $task->forceFill(['embed_links' => $this->appendLink($task->embed_links ?? [], $req, (string) ($m['anchor'] ?? ''))])->save();
                $req->forceFill(['status' => SeoInternalLinkRequirement::STATUS_MATCHED, 'matched_task_id' => $task->id, 'match_source' => 'manual_plan', 'matched_at' => now()])->save();
                $applied++;
            }
        });

        return ['status' => 200, 'body' => ['matched' => $applied, 'rejected' => $rejected, 'pool' => $this->counts($siteId)]];
    }

    /**
     * @param  list<int>  $requirementIds
     * @return array{status: int, body: array<string, mixed>}
     */
    public function unmatch(int $siteId, array $requirementIds): array
    {
        $n = 0;
        foreach (SeoInternalLinkRequirement::query()->where('site_id', $siteId)->whereIn('id', $requirementIds)->where('status', SeoInternalLinkRequirement::STATUS_MATCHED)->get() as $req) {
            $this->release($req);
            $n++;
        }

        return ['status' => 200, 'body' => ['released' => $n, 'pool' => $this->counts($siteId)]];
    }

    /**
     * Fulfilment check (explicit, Manager-triggered): matched requirements whose task finished are verified against
     * the generated article body. Link present → fulfilled. Task failed/cancelled, or finished without the link →
     * back to waiting. Still generating → unchanged.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function verify(int $siteId): array
    {
        $result = ['fulfilled' => 0, 'released' => 0, 'pending' => 0];
        $reqs = SeoInternalLinkRequirement::query()->where('site_id', $siteId)->where('status', SeoInternalLinkRequirement::STATUS_MATCHED)->whereNotNull('matched_task_id')->get();
        foreach ($reqs as $req) {
            $task = SeoProjectTask::query()->find($req->matched_task_id);
            $status = $task instanceof SeoProjectTask ? (string) $task->status : 'missing';
            if (in_array($status, [SeoProjectTask::STATUS_FAILED, SeoProjectTask::STATUS_CANCELLED, SeoProjectTask::STATUS_ARCHIVED, 'missing'], true) || ($task instanceof SeoProjectTask && $task->archived_at !== null)) {
                $this->release($req, 'generation_'.$status);
                $result['released']++;
                continue;
            }
            if ($status !== SeoProjectTask::STATUS_COMPLETED || (int) ($task->article_id ?? 0) <= 0) {
                $result['pending']++;
                continue;
            }
            $body = (string) DB::connection('omi_seo_ai')->table('articles')->where('id', $task->article_id)->value('body');
            if (self::containsLink($body, (string) $req->target_url)) {
                $req->forceFill(['status' => SeoInternalLinkRequirement::STATUS_FULFILLED, 'active_key' => null, 'fulfilled_article_id' => (int) $task->article_id, 'fulfilled_at' => now()])->save();
                $result['fulfilled']++;
            } else {
                $this->release($req, 'generated_without_link');
                $result['released']++;
            }
        }

        return ['status' => 200, 'body' => $result + ['pool' => $this->counts($siteId)]];
    }

    public static function containsLink(string $html, string $url): bool
    {
        $norm = static fn (string $u): string => strtolower(rtrim(html_entity_decode(trim($u)), '/'));
        $target = $norm($url);
        if ($target === '' || preg_match_all('/href\s*=\s*["\']([^"\']+)["\']/i', $html, $m) < 1) {
            return false;
        }
        foreach ($m[1] as $href) {
            if ($norm($href) === $target) {
                return true;
            }
        }

        return false;
    }

    private function release(SeoInternalLinkRequirement $req, ?string $note = null): void
    {
        $url = (string) $req->target_url;
        if ($req->matched_task_id) {
            $task = SeoProjectTask::query()->find($req->matched_task_id);
            if ($task instanceof SeoProjectTask && $task->status !== SeoProjectTask::STATUS_COMPLETED) {
                $task->forceFill(['embed_links' => $this->withoutLink($task->embed_links ?? [], $url) ?: null])->save();
            }
        }
        if ($req->matched_plan_item_id) {
            $item = SeoContentPlanItem::query()->find($req->matched_plan_item_id);
            if ($item instanceof SeoContentPlanItem && $item->state !== SeoContentPlanItem::STATE_TRANSFERRED) {
                $item->forceFill(['embed_links' => $this->withoutLink($item->embed_links ?? [], $url) ?: null])->save();
            }
        }
        if ($req->batch_ref === self::IDEA_BATCH) {
            $req->forceFill(['status' => SeoInternalLinkRequirement::STATUS_DROPPED, 'active_key' => null, 'matched_plan_item_id' => null, 'matched_task_id' => null, 'match_source' => null, 'matched_at' => null])->save();

            return;
        }
        $evidence = $req->evidence ?? [];
        if ($note !== null) {
            $evidence['last_release'] = ['reason' => $note, 'at' => now()->toIso8601String()];
        }
        $req->forceFill([
            'status' => SeoInternalLinkRequirement::STATUS_WAITING,
            'active_key' => SeoInternalLinkRequirement::activeKey((int) $req->site_id, (int) $req->target_article_id),
            'matched_plan_item_id' => null, 'matched_task_id' => null, 'match_source' => null, 'matched_at' => null,
            'evidence' => $evidence,
        ])->save();
    }

    /**
     * @param  list<array<string, mixed>>  $links
     */
    private function rejectReason(?SeoInternalLinkRequirement $req, int $siteId, bool $targetOk, array $links, int $selfArticleId): ?string
    {
        if (! $targetOk) {
            return 'item_not_matchable';
        }
        if (! $req instanceof SeoInternalLinkRequirement || (int) $req->site_id !== $siteId) {
            return 'requirement_not_found';
        }
        if ($req->status !== SeoInternalLinkRequirement::STATUS_WAITING) {
            return 'requirement_not_waiting';
        }
        if ($selfArticleId > 0 && (int) $req->target_article_id === $selfArticleId) {
            return 'self_link';
        }
        if (count($links) >= self::MAX_LINKS_PER_ITEM) {
            return 'too_many_links';
        }
        foreach ($links as $l) {
            if (strtolower(rtrim((string) ($l['target_url'] ?? ''), '/')) === strtolower(rtrim((string) $req->target_url, '/'))) {
                return 'duplicate_target_url';
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $links
     * @return list<array<string, mixed>>
     */
    private function appendLink(array $links, SeoInternalLinkRequirement $req, string $anchor): array
    {
        $links[] = [
            'requirement_id' => (int) $req->id,
            'target_ref' => 'article:'.$req->target_article_id,
            'target_url' => (string) $req->target_url,
            'anchor' => mb_substr(trim($anchor) !== '' ? trim($anchor) : (string) $req->anchor_hint, 0, 200),
        ];

        return $links;
    }

    /**
     * @param  list<array<string, mixed>>  $links
     * @return list<array<string, mixed>>
     */
    private function withoutLink(array $links, string $url): array
    {
        return array_values(array_filter($links, static fn ($l): bool => strtolower(rtrim((string) ($l['target_url'] ?? ''), '/')) !== strtolower(rtrim($url, '/'))));
    }

    private function isUngeneratedDraftTask(SeoProjectTask $task): bool
    {
        if ($task->archived_at !== null || in_array((string) $task->status, [SeoProjectTask::STATUS_COMPLETED, SeoProjectTask::STATUS_WRITING, SeoProjectTask::STATUS_PROCESSING, SeoProjectTask::STATUS_REVIEWING], true)) {
            return false;
        }

        return ! DB::connection('omi_seo_ai')->table('seo_project_run_items')->where('task_id', $task->id)->exists();
    }

    private function activeTargetIds(int $siteId): \Illuminate\Database\Query\Builder
    {
        return DB::connection('omi_seo_ai')->table('seo_internal_link_requirements')->select('target_article_id')->where('site_id', $siteId)->whereNotNull('active_key');
    }
}
