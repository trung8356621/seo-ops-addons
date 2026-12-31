<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentPlanning;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoContentQuarantine;
use Omnichannel\Addons\ContentProjects\Services\Keywords\KeywordPlanReasons;
use Omnichannel\Addons\ContentProjects\Services\Planning\PrepareIdeaContextService;
use Omnichannel\Addons\ContentProjects\Models\SeoInternalLinkRequirement;

/**
 * Agent Content Plan lifecycle (Steps 1, 2, 4 and Cancel). Step 3 lives in {@see ContentPlanPublisher}.
 *
 * Reservations: every item of an active plan holds `reservation_key` (unique) so two active plans can never hold
 * the same website object. Exclude keeps the reservation until the plan ends; Cancel (Step 2 only) and Completion
 * clear them. Quarantine is persistent and is never undone by Cancel or Completion.
 */
final class ContentPlanService
{
    private const CLOSED = 'Kế hoạch đã đóng hoặc đang được xuất bản, không sửa được bài.';

    public const PROPOSAL_FIELDS = ['primary_keyword', 'title', 'description', 'writing_direction'];

    public function __construct(
        private readonly ContentPlanCandidateService $candidates,
        private readonly ContentQuarantineService $quarantine,
    ) {}

    /**
     * Step 1: reserve candidates for a new plan. A shortage is reported (409) unless the Manager explicitly accepts
     * it; the requested ratio itself is never changed.
     *
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function create(int $siteId, array $input, int $actorId): array
    {
        $language = $this->candidates->lang(isset($input['data_language']) ? (string) $input['data_language'] : null);
        $scope = $this->candidates->scope((string) ($input['article_scope'] ?? SeoContentPlan::SCOPE_OUTSIDE));
        if (is_array($input['candidates'] ?? null)) {
            return $this->createExplicit($siteId, $language, $input, $actorId);
        }
        $count = (int) ($input['count'] ?? 0);
        $percent = (int) ($input['rewrite_percent'] ?? 50);
        if ($count < 1 || $count > 200) {
            return $this->error(422, 'invalid_count', 'count must be between 1 and 200.');
        }
        $alloc = $this->candidates->allocation($siteId, $language, $scope, $count, $percent);
        // Owner correction item 10: the client sends the counts it displayed; a mismatch means the preview and the
        // request disagree (stale ratio) — refuse instead of persisting a plan the Manager did not see.
        foreach (['expected_rewrite' => 'rewrite_wanted', 'expected_new' => 'new_wanted'] as $in => $key) {
            if (array_key_exists($in, $input) && (int) $input[$in] !== (int) $alloc[$key]) {
                return ['status' => 409, 'body' => ['error' => ['code' => 'ratio_mismatch', 'message' => sprintf('Số lượng hiển thị (%d rewrite / %d mới) không khớp với yêu cầu %d mục ở %d%% rewrite (%d / %d). Vui lòng kiểm tra lại.', (int) ($input['expected_rewrite'] ?? 0), (int) ($input['expected_new'] ?? 0), $count, $alloc['rewrite_percent'], $alloc['rewrite_wanted'], $alloc['new_wanted'])], 'allocation' => $alloc]];
            }
        }
        if (! $alloc['satisfiable'] && ($input['accept_shortage'] ?? false) !== true) {
            return ['status' => 409, 'body' => ['error' => ['code' => 'candidate_shortage', 'message' => 'Not enough eligible candidates for the requested ratio.'], 'allocation' => $alloc]];
        }

        $plan = null;
        $reserved = ['rewrite' => 0, 'new' => 0];
        $conflicts = 0;
        DB::connection('omi_seo_ai')->transaction(function () use ($siteId, $language, $scope, $alloc, $input, $actorId, &$plan, &$reserved, &$conflicts): void {
            $plan = SeoContentPlan::query()->create([
                'plan_ref' => 'cp_'.Str::lower(Str::ulid()->toBase32()),
                'site_id' => $siteId,
                'language' => $language,
                'status' => SeoContentPlan::STATUS_CANDIDATES,
                'source' => 'agent',
                'requested_count' => $alloc['requested'],
                'rewrite_percent' => $alloc['rewrite_percent'],
                'article_scope' => $scope,
                'title' => mb_substr(trim((string) ($input['title'] ?? '')), 0, 300) ?: null,
                'skill_versions' => is_array($input['skill_versions'] ?? null) ? array_slice($input['skill_versions'], 0, 20) : null,
                'meta' => [
                    'allocation' => $alloc,
                    'conversation_ref' => isset($input['conversation_ref']) ? mb_substr((string) $input['conversation_ref'], 0, 80) : null,
                ],
                'created_by' => $actorId,
            ]);
            foreach (['rewrite' => $alloc['rewrite_wanted'], 'new' => $alloc['new_wanted']] as $kind => $wanted) {
                $tries = 0;
                $exclude = [];
                while ($reserved[$kind] < $wanted && $tries < 3) {
                    $need = $wanted - $reserved[$kind];
                    $rows = $kind === 'rewrite'
                        ? $this->candidates->rewriteCandidates($siteId, $language, $scope, $need, $exclude)
                        : $this->candidates->newCandidates($siteId, $language, $need, $exclude);
                    if ($rows === []) {
                        break;
                    }
                    foreach ($rows as $row) {
                        $exclude[] = (int) $row['object_id'];
                        if ($this->reserve($plan, $kind, $row)) {
                            $reserved[$kind]++;
                        } else {
                            $conflicts++;
                        }
                    }
                    $tries++;
                }
            }
            $meta = $plan->meta ?? [];
            $meta['reserved'] = $reserved;
            $meta['reservation_conflicts'] = $conflicts;
            $plan->forceFill(['meta' => $meta])->save();
        });

        return ['status' => 201, 'body' => ['plan' => $this->present($plan->fresh())]];
    }

    /**
     * V0.4 (Plan V2, WP6) — explicit-candidate mode: the exact records a Manager approved in a Plan V2 group.
     *
     * Every candidate is revalidated right before reservation (same eligibility as parameter mode: website,
     * language, published, quarantine, open Content Project work, active reservations). A rejected candidate is
     * reported with its reason and is NEVER replaced by another record (O5). The approved proposal is preserved as
     * the item's Idea, so Steps 2–4 (edit, Internal Link matching, shared Publish) run unchanged.
     * Full Rewrite keeps the article ID and URL/slug (O8) and carries the new direction into the generation input.
     *
     * @param  array<string, mixed>  $input  {candidates: [{ref, treatment: rewrite|full_rewrite|new, proposal: {...}, urgency?, reason?}], ...}
     * @return array{status: int, body: array<string, mixed>}
     */
    private function createExplicit(int $siteId, ?string $language, array $input, int $actorId): array
    {
        $raw = array_slice(array_values(array_filter((array) $input['candidates'], 'is_array')), 0, 201);
        if ($raw === [] || count($raw) > 200) {
            return $this->error(422, 'invalid_candidates', 'candidates must contain 1–200 records.');
        }
        $scope = SeoContentPlan::SCOPE_ALL;
        $accepted = [];
        $rejected = [];
        $seen = [];
        foreach ($raw as $c) {
            $ref = (string) ($c['ref'] ?? '');
            $treatment = (string) ($c['treatment'] ?? '');
            if (preg_match('/^(article|keyword):([1-9]\d*)$/', $ref, $m) !== 1 || isset($seen[$ref])) {
                $rejected[] = ['ref' => $ref, 'reason' => isset($seen[$ref]) ? 'duplicate' : 'invalid_ref'];
                continue;
            }
            $seen[$ref] = true;
            [$type, $id] = [$m[1], (int) $m[2]];
            if (($type === 'article') !== in_array($treatment, ['rewrite', 'full_rewrite'], true) || ($type === 'keyword' && $treatment !== 'new')) {
                $rejected[] = ['ref' => $ref, 'reason' => 'treatment_mismatch'];
                continue;
            }
            if (! $this->candidates->isEligible($siteId, $language, $scope, $type, $id)) {
                $rejected[] = ['ref' => $ref, 'reason' => $this->candidates->ineligibilityReason($siteId, $language, $type, $id)];
                continue;
            }
            $row = $this->candidates->candidateRow($siteId, $language, $scope, $type, $id);
            if ($row === null) {
                $rejected[] = ['ref' => $ref, 'reason' => 'not_eligible'];
                continue;
            }
            $accepted[] = ['row' => $row, 'candidate' => $c, 'treatment' => $treatment];
        }
        if ($accepted === []) {
            return ['status' => 409, 'body' => ['error' => ['code' => 'no_eligible_candidates', 'message' => 'None of the approved records is still eligible.'], 'rejected' => $rejected]];
        }

        $plan = null;
        $reserved = ['rewrite' => 0, 'new' => 0];
        DB::connection('omi_seo_ai')->transaction(function () use ($siteId, $language, $scope, $input, $actorId, $accepted, &$plan, &$reserved, &$rejected): void {
            $rewrites = count(array_filter($accepted, static fn (array $a): bool => $a['treatment'] !== 'new'));
            $plan = SeoContentPlan::query()->create([
                'plan_ref' => 'cp_'.Str::lower(Str::ulid()->toBase32()),
                'site_id' => $siteId,
                'language' => $language,
                'status' => SeoContentPlan::STATUS_IDEAS,
                'source' => 'agent',
                'requested_count' => count($accepted),
                'rewrite_percent' => (int) round($rewrites * 100 / max(1, count($accepted))),
                'article_scope' => $scope,
                'title' => mb_substr(trim((string) ($input['title'] ?? '')), 0, 300) ?: null,
                'skill_versions' => is_array($input['skill_versions'] ?? null) ? array_slice($input['skill_versions'], 0, 20) : null,
                'meta' => [
                    'mode' => 'explicit',
                    'origin' => is_array($input['origin'] ?? null) ? array_slice($input['origin'], 0, 6) : null,
                    'conversation_ref' => isset($input['conversation_ref']) ? mb_substr((string) $input['conversation_ref'], 0, 80) : null,
                ],
                'created_by' => $actorId,
            ]);
            foreach ($accepted as $a) {
                $kind = $a['treatment'] === 'new' ? SeoContentPlanItem::KIND_NEW : SeoContentPlanItem::KIND_REWRITE;
                if (! $this->reserve($plan, $kind, $a['row'])) {
                    $rejected[] = ['ref' => $a['row']['ref'], 'reason' => 'reserved_by_another_plan'];
                    continue;
                }
                $reserved[$kind]++;
                $item = $plan->items()->where('object_type', $a['row']['object_type'])->where('object_id', $a['row']['object_id'])->first();
                $p = is_array($a['candidate']['proposal'] ?? null) ? $a['candidate']['proposal'] : [];
                $proposal = $this->proposal($p, $item);
                if ($proposal['title'] === '') {
                    $proposal['title'] = (string) ($item->original['title'] ?? $item->original['phrase'] ?? '');
                }
                $proposal += [
                    'reason' => mb_substr(trim((string) ($a['candidate']['reason'] ?? '')), 0, 2000),
                    'recommendation' => 'proceed',
                    'evidence' => [],
                    'treatment' => $a['treatment'],
                    // Rewrite keeps topic + direction (content-based); Full Rewrite = new direction from the new
                    // keyword/title, same article ID and URL (O8).
                    'rewrite_mode' => $a['treatment'] === 'full_rewrite' ? 'keyword' : ($a['treatment'] === 'rewrite' ? 'content' : null),
                    'origin' => 'plan_v2',
                ];
                $item->forceFill([
                    'proposal' => array_filter($proposal, static fn ($v) => $v !== null),
                    'urgency' => max(1, min(5, (int) ($a['candidate']['urgency'] ?? 3))),
                    'state' => SeoContentPlanItem::STATE_IDEA,
                ])->save();
            }
            $meta = $plan->meta ?? [];
            $meta['reserved'] = $reserved;
            $meta['rejected'] = $rejected;
            $plan->forceFill(['meta' => $meta])->save();
        });

        return ['status' => 201, 'body' => ['plan' => $this->present($plan->fresh()), 'rejected' => $rejected]];
    }

    /**
     * Step 2: store Agent Ideas. With `regen` only the listed (selected) items change; identities never change and
     * unlisted Ideas are untouched. Unknown refs are rejected (an Agent cannot add or swap candidates).
     *
     * `$context` is what the Agent was given of the approved Prepare ({basis_ref}); it is checked against the layers
     * in effect and kept with the item. Without it (an older Desktop) nothing is claimed about the Idea's basis.
     *
     * @param  list<array<string, mixed>>  $ideas
     * @param  ?array<string, mixed>  $context
     * @return array{status: int, body: array<string, mixed>}
     */
    public function saveIdeas(SeoContentPlan $plan, array $ideas, bool $regen, array $skillVersions = [], ?int $onlySite = null, ?int $actorId = null, ?array $context = null): array
    {
        if (! $plan->acceptsEdits()) {
            return $this->error(409, 'plan_not_editable', self::CLOSED);
        }
        $items = $plan->items()->when($onlySite !== null, static fn ($q) => $q->where('site_id', $onlySite))->get()->keyBy(static fn (SeoContentPlanItem $i): string => $i->ref());
        $errors = [];
        $linkRejects = [];
        $updated = 0;
        // Read before the transaction: a layer that cannot be read must not cost the Ideas.
        $prepare = $context === null ? null : $this->prepareOf($items->all(), array_slice($ideas, 0, 400), is_string($context['basis_ref'] ?? null) ? $context['basis_ref'] : null);
        DB::connection('omi_seo_ai')->transaction(function () use ($ideas, $items, $regen, $actorId, $prepare, &$errors, &$updated, &$linkRejects): void {
            foreach (array_slice($ideas, 0, 400) as $idx => $idea) {
                $ref = is_array($idea) ? (string) ($idea['ref'] ?? '') : '';
                $item = $items->get($ref);
                if (! $item instanceof SeoContentPlanItem) {
                    $errors[] = ['index' => $idx, 'ref' => $ref, 'message' => 'Unknown candidate reference (not part of this plan).'];
                    continue;
                }
                if (in_array($item->state, [SeoContentPlanItem::STATE_QUARANTINED, SeoContentPlanItem::STATE_TRANSFERRED], true)) {
                    $errors[] = ['index' => $idx, 'ref' => $ref, 'message' => 'Item is '.$item->state.' and cannot change.'];
                    continue;
                }
                $proposal = $this->proposal(is_array($idea['proposal'] ?? null) ? $idea['proposal'] : $idea, $item);
                if ($proposal['title'] === '') {
                    $errors[] = ['index' => $idx, 'ref' => $ref, 'message' => 'proposal.title is required.'];
                    continue;
                }
                $recommendation = ($idea['recommendation'] ?? 'improve') === 'skip' ? 'skip' : 'proceed';
                $state = $item->state;
                if ($item->state === SeoContentPlanItem::STATE_CANDIDATE || $regen) {
                    // A skip recommendation becomes an Exclude the Manager can revert; reservation stays.
                    $state = $recommendation === 'skip' ? SeoContentPlanItem::STATE_EXCLUDED : SeoContentPlanItem::STATE_IDEA;
                }
                $item->forceFill([
                    'proposal' => $proposal + PlanItemContentType::fromIdea($item, $idea) + array_intersect_key($item->proposal ?? [], array_flip(PlanItemContentType::PROPOSAL_KEYS)) + ['reason' => mb_substr(trim((string) ($idea['reason'] ?? '')), 0, 2000), 'recommendation' => $recommendation, 'evidence' => array_slice(array_values(array_filter((array) ($idea['evidence'] ?? []), 'is_string')), 0, 10)]
                        + (isset($prepare['items'][$ref]) ? [PlanItemContext::PREPARE => $prepare['items'][$ref]] : []),
                    'urgency' => max(1, min(5, (int) ($idea['urgency'] ?? 3))),
                    'state' => $state,
                    'regen_count' => $regen ? $item->regen_count + 1 : $item->regen_count,
                ] + ($regen ? $this->unapproved($item) : [])); // a new Idea needs a new approval
                if ($state === SeoContentPlanItem::STATE_EXCLUDED && $recommendation === 'skip' && $item->isDirty('state')) {
                    // The Agent may say why; junk and a block are for a person to decide.
                    $code = (string) ($idea['skip_code'] ?? '');
                    $item->evidence = app(KeywordPlanReasons::class)->added($item, ['code' => in_array($code, KeywordPlanReasons::AGENT_CODES, true) ? $code : null,
                        'article_id' => (int) ($idea['skip_article_id'] ?? 0), 'note' => (string) ($idea['reason'] ?? '')], 'agent', $actorId);
                }
                $item->save();
                if ($state === SeoContentPlanItem::STATE_EXCLUDED) {
                    $this->releaseLinkMatches([$item->id]);
                } elseif (is_array($idea['internal_links'] ?? null)) {
                    foreach (app(InternalLinkPoolService::class)->setItemLinks($item, array_values($idea['internal_links']), false, $actorId)['rejected'] as $r) {
                        $linkRejects[] = ['ref' => $ref] + $r;
                    }
                }
                $updated++;
            }
        });
        if ($plan->status === SeoContentPlan::STATUS_CANDIDATES && $updated > 0) {
            $plan->status = SeoContentPlan::STATUS_IDEAS;
        }
        if ($skillVersions !== []) {
            $plan->skill_versions = array_slice(array_values(array_unique(array_merge($plan->skill_versions ?? [], $skillVersions), SORT_REGULAR)), 0, 40);
        }
        $plan->save();

        return ['status' => $errors === [] ? 200 : 207, 'body' => ['updated' => $updated, 'errors' => $errors, 'link_rejects' => $linkRejects, 'plan' => $this->present($plan->fresh())]
            + ($prepare !== null ? ['prepare_state' => $prepare['state']] : [])];
    }

    /**
     * @param  array<string, SeoContentPlanItem>  $items
     * @param  list<mixed>  $ideas
     * @return array{state: string, items: array<string, array<string, mixed>>}
     */
    private function prepareOf(array $items, array $ideas, ?string $basisRef): array
    {
        $sites = [];
        foreach ($ideas as $idea) {
            $item = is_array($idea) ? ($items[(string) ($idea['ref'] ?? '')] ?? null) : null;
            if ($item !== null) {
                $sites[(int) $item->site_id][$item->ref()] = ['item' => $item, 'sources' => $idea['sources'] ?? null];
            }
        }
        $out = ['state' => PlanItemContext::PREPARE_CURRENT, 'items' => []];
        foreach ($sites as $siteId => $of) {
            $read = app(PrepareIdeaContextService::class)->provenance($siteId, $basisRef, $of);
            $out['items'] += $read['items'];
            $out['state'] = $read['state'] === PlanItemContext::PREPARE_CURRENT ? $out['state'] : $read['state'];
        }

        return $out;
    }

    /**
     * Manual inline edit of proposed fields and/or the per-item instruction (Step 2).
     *
     * @param  array<string, mixed>  $fields
     * @return array{status: int, body: array<string, mixed>}
     */
    public function editItem(SeoContentPlan $plan, string $ref, array $fields, ?int $onlySite = null): array
    {
        if (! $plan->acceptsEdits()) {
            return $this->error(409, 'plan_not_editable', self::CLOSED);
        }
        $item = $this->items($plan, [$ref], $onlySite)[0] ?? null;
        if ($item === null) {
            return $this->error(404, 'item_not_found', 'Item is not part of this plan.');
        }
        if ($item->task_id || in_array($item->state, [SeoContentPlanItem::STATE_TRANSFERRED, SeoContentPlanItem::STATE_QUARANTINED], true)) {
            return $this->error(409, 'item_not_editable', 'Bài đã chuyển sang Content Project hoặc đang cách ly, không sửa được trong kế hoạch.');
        }
        $proposal = $item->proposal ?? [];
        foreach (self::PROPOSAL_FIELDS as $f) {
            if (array_key_exists($f, $fields)) {
                $proposal[$f] = mb_substr(trim((string) $fields[$f]), 0, $f === 'title' || $f === 'primary_keyword' ? 300 : 4000);
            }
        }
        if (array_intersect(PlanItemContentType::PROPOSAL_KEYS, array_keys($fields)) !== []) {
            $chosen = app(PlanItemContentType::class)->choose($item, $fields, $proposal);
            if (isset($chosen['error'])) {
                return $this->error(422, 'content_type_refused', $chosen['error']);
            }
            $proposal = array_filter($chosen['set'] + $proposal, static fn ($v): bool => $v !== null);
        }
        $proposal['manually_edited'] = true;
        $update = ['proposal' => $proposal];
        if (array_key_exists('instruction', $fields)) {
            $update['instruction'] = mb_substr(trim((string) $fields['instruction']), 0, 4000) ?: null;
        }
        if (array_key_exists('urgency', $fields)) {
            $update['urgency'] = max(1, min(5, (int) $fields['urgency']));
        }
        $item->forceFill($update)->save();

        return ['status' => 200, 'body' => ['item' => $this->presentItem($item)]];
    }

    /**
     * Pages the listed items could link to (read only), most useful first. See InternalLinkTargetService.
     *
     * @param  list<string>  $refs
     * @return array{status: int, body: array<string, mixed>}
     */
    public function linkTargets(SeoContentPlan $plan, int $siteId, array $refs, int $perItem): array
    {
        return ['status' => 200, 'body' => app(InternalLinkTargetService::class)->suggest($siteId, $this->items($plan, array_slice($refs, 0, 50), $siteId), $perItem)];
    }

    /**
     * What internal links the given plans can solve on one website (read only): pages nobody links to, links waiting in
     * the pool, and the pages closest to the planned articles.
     *
     * @param  list<SeoContentPlan>  $plans
     * @return array{status: int, body: array<string, mixed>}
     */
    public function linkNeeds(array $plans, int $siteId): array
    {
        $items = SeoContentPlanItem::query()->whereIn('plan_id', array_map(static fn (SeoContentPlan $p): int => (int) $p->id, $plans))->where('site_id', $siteId)
            ->whereNotIn('state', [SeoContentPlanItem::STATE_EXCLUDED, SeoContentPlanItem::STATE_QUARANTINED])->orderBy('id')->limit(200)->get()->all();

        return ['status' => 200, 'body' => app(InternalLinkTargetService::class)->needs($siteId, $items)];
    }

    /**
     * The Owner's internal links of one Idea, replaced as a whole. Not a new approval.
     *
     * @param  list<array<string, mixed>>  $links
     * @return array{status: int, body: array<string, mixed>}
     */
    public function setLinks(SeoContentPlan $plan, int $siteId, string $ref, array $links, int $actorId): array
    {
        if (! $plan->acceptsEdits()) {
            return $this->error(409, 'plan_not_editable', self::CLOSED);
        }
        $item = $this->items($plan, [$ref], $siteId)[0] ?? null;
        if ($item === null) {
            return $this->error(404, 'item_not_found', 'Item is not part of this plan.');
        }
        if ($item->state !== SeoContentPlanItem::STATE_IDEA || $item->task_id) {
            return $this->error(409, 'item_not_editable', 'Chỉ sửa liên kết của Idea chưa bàn giao.');
        }
        $r = app(InternalLinkPoolService::class)->setItemLinks($item, $links, true, $actorId);

        return ['status' => 200, 'body' => ['item' => $this->presentItem($item->fresh()), 'rejected' => $r['rejected']]];
    }

    /**
     * @param  list<string>  $refs
     * @param  array{code?: ?string, article_id?: ?int, note?: ?string}|null  $reason  why (KeywordPlanReasons::CODES); none = not for this period
     * @return array{status: int, body: array<string, mixed>}
     */
    public function setExcluded(SeoContentPlan $plan, array $refs, bool $excluded, ?int $onlySite = null, ?array $reason = null, ?int $actorId = null): array
    {
        if (! $plan->acceptsEdits()) {
            return $this->error(409, 'plan_not_editable', self::CLOSED);
        }
        if ($excluded && ($reason['code'] ?? null) !== null && ! in_array($reason['code'], KeywordPlanReasons::CODES, true)) {
            return $this->error(422, 'invalid_reason', 'Lý do loại không hợp lệ.');
        }
        $n = DB::connection('omi_seo_ai')->transaction(fn (): int => $this->applyExcluded($plan, $refs, $excluded, $onlySite, $reason, $actorId));

        return ['status' => 200, 'body' => ['changed' => $n, 'plan' => $this->present($plan->fresh())]];
    }

    /** @param  list<string>  $refs @param  array<string, mixed>|null  $reason */
    private function applyExcluded(SeoContentPlan $plan, array $refs, bool $excluded, ?int $onlySite, ?array $reason = null, ?int $actorId = null): int
    {
        // A hand-over holds this row until its tasks exist: an article it just gave out is then no longer open here.
        SeoContentPlan::query()->whereKey($plan->id)->lockForUpdate()->first();
        $n = 0;
        $reasons = app(KeywordPlanReasons::class);
        $code = $reason['code'] ?? null;
        foreach ($this->items($plan, $refs, $onlySite) as $item) {
            $open = in_array($item->state, [SeoContentPlanItem::STATE_IDEA, SeoContentPlanItem::STATE_CANDIDATE], true);
            if ($excluded && ($open || ($code !== null && $item->state === SeoContentPlanItem::STATE_EXCLUDED))) {
                $item->evidence = $reasons->added($item, $reason, 'manager', $actorId);
                if (in_array($code, [KeywordPlanReasons::JUNK, KeywordPlanReasons::BLOCK], true) && $item->object_type === SeoContentQuarantine::TYPE_KEYWORD) {
                    // Outlasts the plan: the one persistent store, reopened from there by a person.
                    $this->quarantine->quarantine((int) $item->site_id, SeoContentQuarantine::TYPE_KEYWORD, [(int) $item->object_id], ($reason['note'] ?? null) ?: ($item->proposal['reason'] ?? null), $actorId,
                        $code === KeywordPlanReasons::BLOCK ? SeoContentQuarantine::SOURCE_MANAGER_BLOCK : SeoContentQuarantine::SOURCE_CONTENT_PLAN, (int) $plan->id);
                    $item->forceFill(['state' => SeoContentPlanItem::STATE_QUARANTINED, 'reservation_key' => null] + $this->unapproved($item))->save();
                } else {
                    $item->forceFill(['state' => SeoContentPlanItem::STATE_EXCLUDED] + $this->unapproved($item))->save();
                }
                $this->releaseLinkMatches([$item->id]);
                $n++;
            } elseif (! $excluded && $item->state === SeoContentPlanItem::STATE_EXCLUDED) {
                $proposal = (array) ($item->proposal ?? []);
                // A child plan item starts with a prefilled title and keyword: that is not an Idea yet.
                $isIdea = $proposal !== [] && (! $plan->planning_session_id || isset($proposal['recommendation']) || ! empty($proposal['manually_edited']));
                $item->forceFill(['state' => $isIdea ? SeoContentPlanItem::STATE_IDEA : SeoContentPlanItem::STATE_CANDIDATE, 'evidence' => $reasons->reopened($item, $actorId)])->save();
                $n++;
            }
        }

        return $n;
    }

    /**
     * Persistent Quarantine from Step 2 (shared Quarantine store, website + object).
     *
     * @param  list<string>  $refs
     * @return array{status: int, body: array<string, mixed>}
     */
    public function quarantineItems(SeoContentPlan $plan, array $refs, ?string $reason, int $actorId): array
    {
        if (! $plan->acceptsEdits()) {
            return $this->error(409, 'plan_not_editable', self::CLOSED);
        }
        $n = 0;
        foreach ($this->items($plan, $refs) as $item) {
            if ($item->state === SeoContentPlanItem::STATE_TRANSFERRED) {
                continue;
            }
            $why = $reason ?: ($item->instruction ?: ($item->proposal['reason'] ?? null));
            $this->quarantine->quarantine((int) $item->site_id, (string) $item->object_type, [(int) $item->object_id], $why, $actorId, SeoContentQuarantine::SOURCE_CONTENT_PLAN, (int) $plan->id);
            // D-63: Quarantine is persistent and website-scoped, so the plan's temporary reservation is released (B-58).
            $item->forceFill(['state' => SeoContentPlanItem::STATE_QUARANTINED, 'reservation_key' => null])->save();
            $this->releaseLinkMatches([$item->id]);
            $n++;
        }

        return ['status' => 200, 'body' => ['quarantined' => $n, 'plan' => $this->present($plan->fresh())]];
    }

    /**
     * Cancel is offered in Step 2 (and Step 1) only. Temporary reservations are released; Quarantine stays.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function cancel(SeoContentPlan $plan): array
    {
        if (! in_array($plan->status, [SeoContentPlan::STATUS_CANDIDATES, SeoContentPlan::STATUS_IDEAS], true)) {
            return $this->error(409, 'cancel_not_allowed', 'A plan can be cancelled only before Publish (Step 2).');
        }
        DB::connection('omi_seo_ai')->transaction(function () use ($plan): void {
            $ids = $plan->items()->pluck('id')->all();
            $this->releaseLinkMatches($ids);
            SeoContentPlanItem::query()->where('plan_id', $plan->id)->update(['reservation_key' => null]);
            $plan->forceFill(['status' => SeoContentPlan::STATUS_CANCELLED, 'cancelled_at' => now()])->save();
        });

        return ['status' => 200, 'body' => ['plan' => $this->present($plan->fresh())]];
    }

    /**
     * Step 4: release every temporary reservation. Excluded objects become eligible again; Quarantine stays;
     * transferred objects stay out through their live Content Project task (conflicting planning work).
     */
    public function complete(SeoContentPlan $plan): void
    {
        DB::connection('omi_seo_ai')->transaction(function () use ($plan): void {
            $open = $plan->items()->whereNotIn('state', [SeoContentPlanItem::STATE_TRANSFERRED, SeoContentPlanItem::STATE_EXCLUDED, SeoContentPlanItem::STATE_QUARANTINED])->pluck('id')->all();
            $this->releaseLinkMatches($open);
            SeoContentPlanItem::query()->where('plan_id', $plan->id)->update(['reservation_key' => null]);
            $plan->forceFill(['status' => SeoContentPlan::STATUS_COMPLETED, 'completed_at' => now()])->save();
        });
    }

    /**
     * History-aware investigation context: what earlier plans already decided about these objects.
     *
     * @param  list<string>  $refs
     * @return array<string, list<array<string, mixed>>>
     */
    public function history(int $siteId, array $refs, ?int $exceptPlanId = null): array
    {
        $byType = [];
        foreach ($refs as $ref) {
            if (preg_match('/^(article|keyword):(\d+)$/', (string) $ref, $m) === 1) {
                $byType[$m[1]][] = (int) $m[2];
            }
        }
        $out = [];
        foreach ($byType as $type => $ids) {
            $rows = SeoContentPlanItem::query()->with('plan:id,plan_ref,status,created_at')
                ->where('site_id', $siteId)->where('object_type', $type)->whereIn('object_id', $ids)
                ->when($exceptPlanId !== null, static fn ($q) => $q->where('plan_id', '!=', $exceptPlanId))
                ->orderByDesc('id')->limit(500)->get();
            foreach ($rows as $r) {
                $out[$r->ref()][] = [
                    'plan_ref' => $r->plan?->plan_ref,
                    'plan_status' => $r->plan?->status,
                    'state' => $r->state,
                    'title' => $r->proposal['title'] ?? null,
                    'reason' => $r->proposal['reason'] ?? null,
                    'task_id' => $r->task_id,
                    'at' => $r->updated_at?->toIso8601String(),
                ];
            }
        }

        return $out;
    }

    /** @param list<int> $itemIds */
    public function releaseLinkMatches(array $itemIds): void
    {
        if ($itemIds === []) {
            return;
        }
        app(InternalLinkPoolService::class)->releaseItems($itemIds);
    }

    public function find(string $planRef, array $siteIds): ?SeoContentPlan
    {
        $plan = SeoContentPlan::query()->where('plan_ref', $planRef)->first();

        return $plan instanceof SeoContentPlan && in_array((int) $plan->site_id, $siteIds, true) ? $plan : null;
    }

    /**
     * @param  list<int>  $siteIds
     * @return list<array<string, mixed>>
     */
    public function list(array $siteIds, ?int $siteId = null, int $limit = 50): array
    {
        $q = SeoContentPlan::query()->whereIn('site_id', $siteIds)->orderByDesc('id')->limit(max(1, min(200, $limit)));
        if ($siteId !== null) {
            $q->where('site_id', $siteId);
        }

        return $q->get()->map(fn (SeoContentPlan $p): array => $this->present($p, false))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function present(SeoContentPlan $plan, bool $withItems = true): array
    {
        $counts = SeoContentPlanItem::query()->where('plan_id', $plan->id)->selectRaw('state, kind, count(*) as c')->groupBy('state', 'kind')->get();
        $summary = [];
        foreach ($counts as $c) {
            $summary[$c->state][$c->kind] = (int) $c->c;
        }
        $out = [
            'plan_ref' => $plan->plan_ref,
            'site_ref' => 'site:'.$plan->site_id,
            'data_language' => $plan->language ?? 'all',
            'status' => $plan->status,
            'step' => $plan->step(),
            'title' => $plan->title,
            'requested_count' => $plan->requested_count,
            'rewrite_percent' => $plan->rewrite_percent,
            'article_scope' => $plan->article_scope,
            'mode' => $plan->meta['mode'] ?? 'parameters',
            'origin' => $plan->meta['origin'] ?? null,
            'allocation' => $plan->meta['allocation'] ?? null,
            'reserved' => $plan->meta['reserved'] ?? null,
            'publish' => $plan->meta['publish'] ?? null,
            'skill_versions' => $plan->skill_versions ?? [],
            'summary' => $summary,
            'can_cancel' => in_array($plan->status, [SeoContentPlan::STATUS_CANDIDATES, SeoContentPlan::STATUS_IDEAS], true),
            'created_at' => $plan->created_at?->toIso8601String(),
            'completed_at' => $plan->completed_at?->toIso8601String(),
            'cancelled_at' => $plan->cancelled_at?->toIso8601String(),
        ];
        if ($withItems) {
            $items = $plan->items()->orderBy('id')->get();
            $types = app(PlanItemContentType::class)->forItems($items);
            $out['items'] = $items->map(fn (SeoContentPlanItem $i): array => $this->presentItem($i) + $types[(int) $i->id])->all();
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function presentItem(SeoContentPlanItem $i): array
    {
        return [
            'ref' => $i->ref(),
            'site_id' => (int) $i->site_id,
            'kind' => $i->kind,
            'object_type' => $i->object_type,
            'object_id' => $i->object_id,
            'state' => $i->state,
            'reserved' => $i->reservation_key !== null,
            'original' => $i->original ?? [],
            'proposal' => $i->proposal,
            'instruction' => $i->instruction,
            'exclusion' => $i->state === SeoContentPlanItem::STATE_CANDIDATE || $i->state === SeoContentPlanItem::STATE_IDEA ? null : KeywordPlanReasons::latest($i->evidence),
            'urgency' => $i->urgency,
            'embed_links' => $i->embed_links ?? [],
            'regen_count' => $i->regen_count,
            'approved_at' => $i->approved_at?->toIso8601String(),
            'task_id' => $i->task_id,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function reserve(SeoContentPlan $plan, string $kind, array $row): bool
    {
        $type = (string) $row['object_type'];
        $id = (int) $row['object_id'];
        $original = $row;
        unset($original['ref'], $original['object_type'], $original['object_id']);
        try {
            DB::connection('omi_seo_ai')->transaction(function () use ($plan, $kind, $type, $id, $original): void {
                SeoContentPlanItem::query()->create([
                    'plan_id' => $plan->id,
                    'site_id' => $plan->site_id,
                    'kind' => $kind,
                    'object_type' => $type,
                    'object_id' => $id,
                    'reservation_key' => SeoContentPlanItem::reservationKey((int) $plan->site_id, $type, $id),
                    'state' => SeoContentPlanItem::STATE_CANDIDATE,
                    'original' => $original,
                ]);
            });

            return true;
        } catch (QueryException) {
            return false; // reserved concurrently by another active plan
        }
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, string>
     */
    private function proposal(array $raw, SeoContentPlanItem $item): array
    {
        $original = $item->original ?? [];
        $keyword = trim((string) ($raw['primary_keyword'] ?? ''));
        if ($keyword === '') {
            // Primary keyword changes only when the Agent proposes one; otherwise keep the original.
            $keyword = (string) ($original['focus_keyword'] ?? $original['phrase'] ?? '');
        }

        return [
            'primary_keyword' => mb_substr($keyword, 0, 300),
            'title' => mb_substr(trim((string) ($raw['title'] ?? '')), 0, 300),
            'description' => mb_substr(trim((string) ($raw['description'] ?? '')), 0, 4000),
            'writing_direction' => mb_substr(trim((string) ($raw['writing_direction'] ?? '')), 0, 4000),
        ];
    }

    /**
     * @param  list<string>  $refs
     * @return list<SeoContentPlanItem>
     */
    private function items(SeoContentPlan $plan, array $refs, ?int $onlySite = null): array
    {
        $out = [];
        foreach (array_slice(array_unique(array_map('strval', $refs)), 0, 400) as $ref) {
            if (preg_match('/^(article|keyword):(\d+)$/', $ref, $m) !== 1) {
                continue;
            }
            $item = SeoContentPlanItem::query()->where('plan_id', $plan->id)->where('object_type', $m[1])->where('object_id', (int) $m[2])
                ->when($onlySite !== null, static fn ($q) => $q->where('site_id', $onlySite))->first();
            if ($item instanceof SeoContentPlanItem) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /** @return array<string, null> */
    private function unapproved(SeoContentPlanItem $item): array
    {
        return array_key_exists('approved_at', $item->getAttributes()) ? ['approved_at' => null, 'approved_by' => null] : [];
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function error(int $status, string $code, string $message): array
    {
        return ['status' => $status, 'body' => ['error' => ['code' => $code, 'message' => $message]]];
    }
}
