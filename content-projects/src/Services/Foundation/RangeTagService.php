<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\SearchFoundation\Contracts\TopicTagProtection;
use Omnichannel\Addons\SearchIntelligence\Services\Semantic\SemanticAnalyticsClient;

/**
 * KF Architecture Revision P3 — Canonical (Range) Tags (QĐ-1, QĐ-2, QĐ-6).
 *
 * - One Canonical Tag per label inside an Industry + account owner scope; Skill Tags are never duplicated per website.
 * - Tag ↔ Topic: a Catalog Topic (stable id inside the catalog revision) or a website Topic (site-isolated).
 * - Keyword ↔ Tag mapping is per website. No Skill Node is stored: it is traced through the Catalog Topic in the
 *   active catalog revision.
 * - Dedup: exact after normalization inside the same scope (Backend); semantic near-duplicates are only candidates
 *   that put the new Tag in Review — never an automatic merge. The user resolves Review.
 * - A Topic that carries Tags is protected (delete / dissolve / merge / recluster refuse it; catalog activation may
 *   not drop it). Adding Topics is always allowed.
 *
 * Distinct from `seo_semantic_tags` (Internal Link / Article Editor), Quality Tags and `seo_topic_tags` (user labels).
 */
final class RangeTagService implements TopicTagProtection
{
    private const C = 'omi_seo_ai';

    public const SOURCE_GENERATE = 'generate';

    public const SOURCE_REVIEW = 'review';

    public const SOURCE_AUDIT = 'audit';

    public const STATE_ACTIVE = 'active';

    public const STATE_REVIEW = 'review';

    /** Cosine floor for a *review candidate* (not a merge). Calibrated by the Owner Benchmark Kit. */
    public const CANDIDATE_THRESHOLD = 0.85;

    public function __construct(private readonly ?SemanticAnalyticsClient $semantic = null) {}

    public static function ready(): bool
    {
        return Schema::connection(self::C)->hasTable('seo_range_tags');
    }

    /** @return array{label: string, key: string} */
    public static function normalize(string $label): array
    {
        $clean = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $label)), 0, 160);
        $key = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($clean))));

        return ['label' => $clean, 'key' => mb_substr($key, 0, 160)];
    }

    /** @return array{industry_context_key: string, account_owner_id: int} */
    public function scopeForSite(int $siteId): array
    {
        $site = Site::query()->find($siteId);
        $key = $site instanceof Site ? trim((string) $site->getMeta('seo_industry_context_key')) : '';
        $owner = $site instanceof Site ? (int) $site->user_id : 0;
        if ($key === '' || $owner <= 0) {
            throw new \RuntimeException('RANGE_TAG_SCOPE_MISSING: website has no confirmed Industry or owner.', 422);
        }

        return ['industry_context_key' => $key, 'account_owner_id' => $owner];
    }

    /**
     * Persist one Generate Tags V3 session (lines already deduplicated by the Agent inside the session).
     * Line: {label, topics: [topic keys], merged?: [labels]} or {reuse: tag id|label, topics: [...]}.
     * Topic key: `catalog:{catalogTopicId}` or `site:{siteId}:topic:{topicId}`.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    public function saveGenerated(string $industryKey, int $ownerId, array $lines, ?string $runRef = null, ?int $actorId = null, ?int $onlySiteId = null): array
    {
        $this->assertReady();
        $this->onlySiteId = $onlySiteId;
        try {
            return $this->saveGeneratedInScope($industryKey, $ownerId, $lines, $runRef, $actorId);
        } finally {
            $this->onlySiteId = null;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function saveGeneratedInScope(string $industryKey, int $ownerId, array $lines, ?string $runRef, ?int $actorId, bool $regenerated = false): array
    {
        $this->semanticChecked = true;
        $catalogTopics = $this->catalogTopicIds($industryKey, $ownerId);
        // K19: Website Topics without any Tag before this session are the Topics the user added → Semantic Scan after save.
        $websiteKeys = [];
        foreach ($lines as $line) {
            foreach (is_array($line) ? (array) ($line['topics'] ?? []) : [] as $ref) {
                if (preg_match('/^site:[1-9]\d*:topic:[1-9]\d*$/', trim((string) $ref)) === 1) {
                    $websiteKeys[trim((string) $ref)] = true;
                }
            }
        }
        $alreadyTagged = $websiteKeys === [] ? [] : array_fill_keys(DB::connection(self::C)->table('seo_range_tag_topics')
            ->whereIn('topic_key', array_keys($websiteKeys))->distinct()->pluck('topic_key')->all(), true);
        $out = ['created' => 0, 'reused_exact' => 0, 'reused' => 0, 'review' => 0, 'inherited_merges' => 0, 'relations' => 0, 'rejected' => []];
        $newTags = [];
        DB::connection(self::C)->transaction(function () use ($industryKey, $ownerId, $lines, $catalogTopics, $regenerated, &$out, &$newTags): void {
            $db = DB::connection(self::C);
            $aliases = $this->mergedAliases($industryKey, $ownerId);
            foreach (array_slice($lines, 0, 2000) as $i => $line) {
                if (! is_array($line)) {
                    $out['rejected'][] = ['line' => $i, 'reason' => 'invalid_line'];

                    continue;
                }
                $topics = [];
                foreach ((array) ($line['topics'] ?? []) as $ref) {
                    $topic = $this->parseTopicKey((string) $ref, $industryKey, $ownerId, $catalogTopics);
                    if ($topic === null) {
                        $out['rejected'][] = ['line' => $i, 'reason' => 'topic_out_of_scope', 'topic' => mb_substr((string) $ref, 0, 80)];

                        continue;
                    }
                    $topics[$topic['topic_key']] = $topic;
                }
                if ($topics === []) {
                    $out['rejected'][] = ['line' => $i, 'reason' => 'no_valid_topic'];

                    continue;
                }
                if (isset($line['reuse'])) {
                    $tag = is_numeric($line['reuse'])
                        ? $db->table('seo_range_tags')->where('id', (int) $line['reuse'])->where('industry_context_key', $industryKey)->where('account_owner_id', $ownerId)->first()
                        : $db->table('seo_range_tags')->where('industry_context_key', $industryKey)->where('account_owner_id', $ownerId)->where('label_key', self::normalize((string) $line['reuse'])['key'])->first();
                    if (! $tag) {
                        $out['rejected'][] = ['line' => $i, 'reason' => 'reuse_not_found'];

                        continue;
                    }
                    $out['reused']++;
                    $out['relations'] += $this->attachTopics((int) $tag->id, $topics, self::SOURCE_GENERATE);

                    continue;
                }
                $n = self::normalize((string) ($line['label'] ?? ''));
                if ($n['key'] === '') {
                    $out['rejected'][] = ['line' => $i, 'reason' => 'empty_label'];

                    continue;
                }
                $existing = $db->table('seo_range_tags')->where('industry_context_key', $industryKey)->where('account_owner_id', $ownerId)->where('label_key', $n['key'])->first();
                if (! $existing && isset($aliases[$n['key']])) {
                    // Already refused as a separate Tag (merged in Tag Review): that decision holds in every later run.
                    $out['inherited_merges']++;
                    $out['relations'] += $this->attachTopics($aliases[$n['key']], $topics, self::SOURCE_GENERATE);

                    continue;
                }
                if ($existing) {
                    $out['reused_exact']++; // exact duplicate after normalization, same scope: one Tag, all relations kept
                    $out['relations'] += $this->attachTopics((int) $existing->id, $topics, self::SOURCE_GENERATE);
                    $note = $existing->review_note ? (json_decode((string) $existing->review_note, true) ?: []) : [];
                    if ((string) $existing->state === self::STATE_REVIEW && ($note['regenerated'] ?? false) === true && empty($note['near_duplicates']) && empty($note['resolved'])) {
                        // Queued only because it was new in an earlier regenerate, without any conflict: evaluated again now.
                        $db->table('seo_range_tags')->where('id', $existing->id)->update(['state' => self::STATE_ACTIVE, 'updated_at' => now()]);
                        $newTags[(int) $existing->id] = (string) $existing->label;
                    }

                    continue;
                }
                $merged = array_values(array_unique(array_filter(array_map(static fn ($m) => self::normalize((string) $m)['label'], (array) ($line['merged'] ?? [])))));
                $id = (int) $db->table('seo_range_tags')->insertGetId([
                    'industry_context_key' => $industryKey, 'account_owner_id' => $ownerId, 'label' => $n['label'], 'label_key' => $n['key'],
                    'state' => self::STATE_ACTIVE,
                    'review_note' => ($regenerated || $merged !== []) ? json_encode(array_filter(['regenerated' => $regenerated ?: null, 'merged_in_session' => $merged ?: null]), JSON_UNESCAPED_UNICODE) : null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $out['created']++;
                $out['relations'] += $this->attachTopics($id, $topics, self::SOURCE_GENERATE);
                $newTags[$id] = $n['label'];
            }
        });
        // Auto Allow: an ordinary new Tag is active at once, also when Tags are regenerated. Only a near-duplicate waits.
        $out['review'] = $this->flagNearDuplicates($industryKey, $ownerId, $newTags);
        $out['auto_allowed'] = count($newTags) - $out['review'];
        $out['near_duplicate_check'] = $newTags === [] ? 'not_needed' : ($this->semanticChecked ? 'done' : 'unavailable');
        $newlyTagged = $websiteKeys === [] ? [] : DB::connection(self::C)->table('seo_range_tag_topics')
            ->whereIn('topic_key', array_keys(array_diff_key($websiteKeys, $alreadyTagged)))->distinct()->pluck('topic_key')->all();
        $out['semantic_scan'] = $newlyTagged === [] ? [] : app(FoundationTopicScopeService::class)->scanNewlyTaggedTopics($newlyTagged, $actorId);

        return $out + ['run_ref' => $runRef];
    }

    /** false when the last near-duplicate check could not run (Semantic Engine off or failing): reported, never hidden. */
    private bool $semanticChecked = true;

    /**
     * Labels merged into another Tag by a Tag Review decision (kept as `aliases` of the surviving Tag).
     *
     * @return array<string, int>  label key => surviving Tag id
     */
    private function mergedAliases(string $industryKey, int $ownerId): array
    {
        $out = [];
        foreach (DB::connection(self::C)->table('seo_range_tags')->where('industry_context_key', $industryKey)->where('account_owner_id', $ownerId)
            ->whereNotNull('review_note')->orderBy('id')->get(['id', 'review_note']) as $t) {
            foreach ((array) ((json_decode((string) $t->review_note, true) ?: [])['aliases'] ?? []) as $label) {
                $key = self::normalize((string) $label)['key'];
                if ($key !== '') {
                    $out[$key] ??= (int) $t->id;
                }
            }
        }

        return $out;
    }

    /** Website the current saveGenerated() call is restricted to (site-scoped workflow action); null = whole scope. */
    private ?int $onlySiteId = null;

    /**
     * B1 — workflow entry: persist one Generate Tags session for a website. The Industry/owner scope is derived from the
     * website (never from the caller) and Website Topic keys must belong to this website. Idempotent: a retry of the same
     * lines reuses the exact Tags and existing relations (0 new rows), and the Semantic Scan only runs for Topics that
     * had no Tag before the call.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    public function saveGeneratedForSite(int $siteId, array $lines, ?int $actorId = null, ?string $requestRef = null, bool $regenerated = false): array
    {
        $scope = $this->scopeForSite($siteId);
        if ($lines === []) {
            throw new \InvalidArgumentException('RANGE_TAG_LINES_REQUIRED: Generate Tags output has no Tag line.');
        }
        $this->onlySiteId = $siteId;
        try {
            $result = $this->saveGeneratedInScope($scope['industry_context_key'], $scope['account_owner_id'], array_slice($lines, 0, 2000),
                $requestRef !== null ? mb_substr($requestRef, 0, 40) : null, $actorId, $regenerated);
        } finally {
            $this->onlySiteId = null;
        }

        return $result + ['status' => $this->statusForSite($siteId)];
    }

    /**
     * B1 — what Generate Tags must cover for a website: Catalog Topics of the active catalog + the website's Topics that
     * carry no Tag relation yet (any state). Nothing tagged ⇒ full run; otherwise incremental (only the new Topics).
     * Topic data only: no Ideas, no Strategy, no Keywords.
     *
     * @return array<string, mixed>
     */
    public function planForSite(int $siteId, bool $regenerate = false): array
    {
        $this->assertReady();
        $scope = $this->scopeForSite($siteId);
        [$catalogTopics, $revision] = $this->catalogTopicsForGenerate($scope);
        $tagged = $this->taggedTopicKeys($scope, $siteId);
        $catalog = $regenerate ? array_values($catalogTopics) : array_values(array_filter($catalogTopics, static fn (array $t): bool => ! isset($tagged['catalog:'.$t['id']])));
        $website = [];
        foreach (DB::connection(self::C)->table('seo_topics')->where('site_id', $siteId)->orderBy('id')->get(['id', 'name']) as $t) {
            if ($regenerate || ! isset($tagged['site:'.$siteId.':topic:'.$t->id])) {
                $website[] = ['id' => 'topic:'.(int) $t->id, 'name' => (string) $t->name];
            }
        }

        return [
            'site_id' => $siteId,
            'mode' => $regenerate ? 'regenerate_review' : ($tagged === [] ? 'full' : 'incremental'),
            'catalog_revision' => $revision,
            'catalog_topics' => array_slice($catalog, 0, 400),
            'website_topics' => array_slice($website, 0, 400),
            'status' => $this->statusForSite($siteId),
        ];
    }

    /**
     * B1/B2 — Tag readiness of a website: every Catalog Topic and every Website Topic has a Tag relation, at least one
     * active Tag, and no Tag of this website's scope waits in Review. Only near-duplicates need a user decision.
     *
     * @return array<string, mixed>
     */
    public function statusForSite(int $siteId): array
    {
        if (! self::ready()) {
            return ['migrated' => false, 'ready' => false, 'next_step' => 'migrate', 'active_tags' => 0, 'review_required' => 0,
                'untagged_catalog_topics' => null, 'untagged_website_topics' => null, 'catalog_topics' => null];
        }
        $scope = $this->scopeForSite($siteId);
        [$catalogTopics] = $this->catalogTopicsForGenerate($scope);
        $tagged = $this->taggedTopicKeys($scope, $siteId);
        $untaggedCatalog = count(array_filter($catalogTopics, static fn (array $t): bool => ! isset($tagged['catalog:'.$t['id']])));
        $untaggedWebsite = 0;
        foreach (DB::connection(self::C)->table('seo_topics')->where('site_id', $siteId)->pluck('id') as $id) {
            $untaggedWebsite += isset($tagged['site:'.$siteId.':topic:'.$id]) ? 0 : 1;
        }
        $active = count($this->tagIndexForSite($siteId));
        $review = count($this->reviewForSite($siteId));
        $next = $catalogTopics === [] ? 'skill_catalog'
            : (($untaggedCatalog + $untaggedWebsite) > 0 || $active === 0 ? 'generate_tags' : ($review > 0 ? 'review_tags' : null));

        return [
            'migrated' => true, 'ready' => $next === null, 'next_step' => $next, 'active_tags' => $active, 'review_required' => $review,
            'catalog_topics' => count($catalogTopics), 'untagged_catalog_topics' => $untaggedCatalog, 'untagged_website_topics' => $untaggedWebsite,
        ];
    }

    /**
     * B1 — Review Tags that concern this website (its Topics or Catalog Topics of its scope), with their near-duplicate
     * candidates. Valid Tags are active immediately; only these need a user decision (keep | merge into a candidate).
     *
     * @return list<array<string, mixed>>
     */
    public function reviewForSite(int $siteId): array
    {
        if (! self::ready()) {
            return [];
        }
        $scope = $this->scopeForSite($siteId);
        $rows = DB::connection(self::C)->table('seo_range_tags as t')
            ->join('seo_range_tag_topics as tt', 'tt.tag_id', '=', 't.id')
            ->where('t.industry_context_key', $scope['industry_context_key'])->where('t.account_owner_id', $scope['account_owner_id'])
            ->where('t.state', self::STATE_REVIEW)
            ->where(static fn ($q) => $q->where('tt.topic_kind', 'catalog')->orWhere('tt.site_id', $siteId))
            ->orderBy('t.id')->limit(2000)->get(['t.id', 't.label', 't.review_note', 'tt.topic_key']);
        $by = [];
        foreach ($rows as $r) {
            $id = (int) $r->id;
            if (! isset($by[$id])) {
                $note = $r->review_note ? (json_decode((string) $r->review_note, true) ?: []) : [];
                $by[$id] = ['id' => $id, 'label' => (string) $r->label, 'topics' => [], 'near_duplicates' => array_values((array) ($note['near_duplicates'] ?? []))];
            }
            $by[$id]['topics'][] = (string) $r->topic_key;
        }

        return array_values($by);
    }

    /**
     * @param  array{industry_context_key: string, account_owner_id: int}  $scope
     * @return array<string, true> topic keys (catalog of the scope + this website) that carry at least one Tag
     */
    private function taggedTopicKeys(array $scope, int $siteId): array
    {
        return array_fill_keys(DB::connection(self::C)->table('seo_range_tag_topics as tt')->join('seo_range_tags as t', 't.id', '=', 'tt.tag_id')
            ->where('t.industry_context_key', $scope['industry_context_key'])->where('t.account_owner_id', $scope['account_owner_id'])
            ->where(static fn ($q) => $q->where('tt.topic_kind', 'catalog')->orWhere('tt.site_id', $siteId))
            ->distinct()->pluck('tt.topic_key')->map(static fn ($v): string => (string) $v)->all(), true);
    }

    /**
     * @param  array{industry_context_key: string, account_owner_id: int}  $scope
     * @return array{0: list<array{id: string, name: string, description: string}>, 1: int|null}
     */
    private function catalogTopicsForGenerate(array $scope): array
    {
        $catalog = app(IndustrySkillCatalogService::class)->active($scope['industry_context_key'], $scope['account_owner_id']);
        $out = [];
        foreach ((array) ($catalog['nodes'] ?? []) as $n) {
            foreach ((array) ($n['topics'] ?? []) as $t) {
                if (is_array($t) && isset($t['id']) && ! isset($out[(string) $t['id']])) {
                    $out[(string) $t['id']] = ['id' => (string) $t['id'], 'name' => (string) ($t['name'] ?? ''), 'description' => mb_substr((string) ($t['description'] ?? ''), 0, 400)];
                }
            }
        }

        return [array_values($out), isset($catalog['catalog_revision']) ? (int) $catalog['catalog_revision'] : null];
    }

    /**
     * QĐ-2: Semantic Engine finds near-duplicates between the new Tags and the existing Tags of the whole scope. A hit
     * puts the new Tag in Review with its candidates; nothing is merged. Semantic down ⇒ no Review (logged in result).
     *
     * @param  array<int, string>  $newTags
     */
    private function flagNearDuplicates(string $industryKey, int $ownerId, array $newTags): int
    {
        if ($newTags === []) {
            return 0;
        }
        $existing = DB::connection(self::C)->table('seo_range_tags')->where('industry_context_key', $industryKey)->where('account_owner_id', $ownerId)
            ->whereNotIn('id', array_keys($newTags))->orderBy('id')->limit(2000)->pluck('label', 'id')->all();
        if ($existing === []) {
            return 0;
        }
        $candidates = $this->semanticCandidates($newTags, $existing);
        $flagged = 0;
        foreach ($candidates as $newId => $list) {
            if ($list === []) {
                continue;
            }
            $row = DB::connection(self::C)->table('seo_range_tags')->where('id', $newId)->first();
            $note = $row && $row->review_note ? (json_decode((string) $row->review_note, true) ?: []) : [];
            $note['near_duplicates'] = $list;
            DB::connection(self::C)->table('seo_range_tags')->where('id', $newId)->update([
                'state' => self::STATE_REVIEW, 'review_note' => json_encode($note, JSON_UNESCAPED_UNICODE), 'updated_at' => now(),
            ]);
            $flagged++;
        }

        return $flagged;
    }

    /**
     * @param  array<int, string>  $newTags  id => label
     * @param  array<int, string>  $existing  id => label
     * @return array<int, list<array{tag_id: int, label: string, score: float}>>
     */
    public function semanticCandidates(array $newTags, array $existing): array
    {
        $client = $this->semantic ?? app(SemanticAnalyticsClient::class);
        if ($client === null || ! (bool) config('semantic.enabled', false)) {
            $this->semanticChecked = false;

            return [];
        }
        $concepts = [];
        foreach ($existing as $id => $label) {
            $concepts[] = ['key' => 'tag:'.$id, 'positive_examples' => [$label], 'match_mode' => 'semantic', 'matching_strategy' => 'semantic'];
        }
        $out = [];
        foreach (array_chunk($newTags, 100, true) as $chunk) {
            $entities = [];
            foreach ($chunk as $id => $label) {
                $entities[] = ['ref' => 'tag:'.$id, 'text' => $label];
            }
            try {
                $response = $client->postJson('/v1/concept-matches/analyses', ['scope_ref' => 'kf-range-tags', 'entities' => $entities, 'concepts' => $concepts], 'kf-range-tag-dedup');
            } catch (\Throwable $e) {
                report($e);
                $this->semanticChecked = false;

                return $out;
            }
            foreach ((array) ($response['entities'] ?? []) as $ent) {
                $newId = (int) substr((string) ($ent['ref'] ?? ''), 4);
                $hits = [];
                foreach ((array) ($ent['concepts'] ?? []) as $c) {
                    $score = isset($c['positive_max']) && is_numeric($c['positive_max']) ? (float) $c['positive_max'] : null;
                    $tid = (int) substr((string) ($c['key'] ?? ''), 4);
                    if ($score !== null && $score >= self::CANDIDATE_THRESHOLD && isset($existing[$tid])) {
                        $hits[] = ['tag_id' => $tid, 'label' => $existing[$tid], 'score' => round($score, 4)];
                    }
                }
                usort($hits, static fn ($a, $b) => $b['score'] <=> $a['score']);
                $out[$newId] = array_slice($hits, 0, 5);
            }
        }

        return $out;
    }

    /**
     * User resolves a Review Tag: keep it, or merge it into an existing Tag of the same scope (all relations move).
     *
     * @return array<string, mixed>
     */
    public function resolveReview(int $siteId, int $tagId, string $action, ?int $intoTagId, int $actorId): array
    {
        $this->assertReady();
        // B1 ownership: the Tag (and the merge target, checked in the transaction) must belong to the Industry/owner
        // scope of the caller's website; anything else is reported as not found before any data is read or changed.
        $scope = $this->scopeForSite($siteId);
        $owned = DB::connection(self::C)->table('seo_range_tags')->where('id', $tagId)
            ->where('industry_context_key', $scope['industry_context_key'])->where('account_owner_id', $scope['account_owner_id'])->first(['state']);
        if (! $owned) {
            throw new \RuntimeException('RANGE_TAG_NOT_FOUND: Tag is not in this website scope.', 404);
        }
        if ($action === 'keep' && (string) $owned->state === self::STATE_ACTIVE) {
            return ['tag_id' => $tagId, 'state' => self::STATE_ACTIVE, 'unchanged' => true]; // retry of a keep
        }
        if ((string) $owned->state !== self::STATE_REVIEW) {
            throw new \RuntimeException('RANGE_TAG_NOT_IN_REVIEW: only a Review Tag can be resolved.', 409);
        }
        // K19: a Review Tag of a newly added Topic becomes usable for the Semantic Scan once the user resolves it
        // (only this website's Topics: another website of the owner is outside the caller's action).
        $websiteTopics = DB::connection(self::C)->table('seo_range_tag_topics')->where('tag_id', $tagId)->where('topic_kind', 'website')
            ->where('site_id', $siteId)->pluck('topic_key')->all();
        $result = $this->resolveReviewTx($tagId, $action, $intoTagId, $actorId);
        if ($websiteTopics !== []) {
            $result['semantic_scan'] = app(FoundationTopicScopeService::class)->scanNewlyTaggedTopics($websiteTopics, $actorId);
        }

        return $result;
    }

    /**
     * Batch-resolve pending Review Tags (e.g. from Automated Agent Review).
     * Validates every decision against reviewForSite($siteId) and near_duplicates candidates,
     * then reuses resolveReview() for each valid item. Invalid items are refused without touching other Tags.
     *
     * @param  list<array<string, mixed>>  $decisions
     * @return array<string, mixed>
     */
    public function resolveReviewBatch(int $siteId, array $decisions, int $actorId): array
    {
        $this->assertReady();
        $pending = $this->reviewForSite($siteId);
        $pendingById = [];
        foreach ($pending as $row) {
            $pendingById[(int) $row['id']] = $row;
        }

        $kept = 0;
        $merged = 0;
        $applied = [];
        $failed = [];
        $semanticScan = [];
        $seen = [];

        foreach ($decisions as $item) {
            $tagId = isset($item['tag_id']) && is_numeric($item['tag_id']) ? (int) $item['tag_id'] : 0;
            $decision = strtolower(trim((string) ($item['decision'] ?? $item['action'] ?? '')));
            if ($tagId <= 0 || isset($seen[$tagId])) {
                continue;
            }
            $seen[$tagId] = true;

            if (! isset($pendingById[$tagId])) {
                $failed[] = ['tag_id' => $tagId, 'decision' => $decision, 'reason' => 'not_in_review_or_out_of_scope'];
                continue;
            }
            if (! in_array($decision, ['keep', 'merge'], true)) {
                $failed[] = ['tag_id' => $tagId, 'decision' => $decision, 'reason' => 'invalid_decision'];
                continue;
            }

            $intoTagId = null;
            if ($decision === 'merge') {
                $intoTagId = isset($item['into_tag_id']) && is_numeric($item['into_tag_id']) ? (int) $item['into_tag_id'] : 0;
                $allowed = array_map(static fn ($c): int => (int) ($c['tag_id'] ?? 0), (array) ($pendingById[$tagId]['near_duplicates'] ?? []));
                if ($intoTagId <= 0 || $intoTagId === $tagId || ! in_array($intoTagId, $allowed, true)) {
                    $failed[] = ['tag_id' => $tagId, 'decision' => $decision, 'into_tag_id' => $intoTagId, 'reason' => 'invalid_merge_target'];
                    continue;
                }
            }

            try {
                $res = $this->resolveReview($siteId, $tagId, $decision, $intoTagId, $actorId);
                if ($decision === 'keep') {
                    $kept++;
                } else {
                    $merged++;
                }
                if (isset($res['semantic_scan']) && is_array($res['semantic_scan'])) {
                    $semanticScan[] = $res['semantic_scan'];
                }
                $applied[] = ['tag_id' => $tagId, 'decision' => $decision, 'into_tag_id' => $intoTagId, 'result' => $res];
            } catch (\Throwable $e) {
                $failed[] = ['tag_id' => $tagId, 'decision' => $decision, 'into_tag_id' => $intoTagId, 'reason' => $e->getMessage()];
            }
        }

        return [
            'kept' => $kept,
            'merged' => $merged,
            'applied' => $applied,
            'failed' => $failed,
            'semantic_scan' => $semanticScan,
            'status' => $this->statusForSite($siteId),
        ];
    }

    /** @return array<string, mixed> */
    private function resolveReviewTx(int $tagId, string $action, ?int $intoTagId, int $actorId): array
    {
        return DB::connection(self::C)->transaction(function () use ($tagId, $action, $intoTagId, $actorId): array {
            $db = DB::connection(self::C);
            $tag = $db->table('seo_range_tags')->where('id', $tagId)->lockForUpdate()->first();
            if (! $tag) {
                throw new \RuntimeException('RANGE_TAG_NOT_FOUND', 404);
            }
            $note = $tag->review_note ? (json_decode((string) $tag->review_note, true) ?: []) : [];
            $note['resolved'] = ['action' => $action, 'into' => $intoTagId, 'by' => $actorId, 'at' => now()->toIso8601String()];
            if ($action === 'keep') {
                $db->table('seo_range_tags')->where('id', $tagId)->update(['state' => self::STATE_ACTIVE, 'review_note' => json_encode($note, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);

                return ['tag_id' => $tagId, 'state' => self::STATE_ACTIVE];
            }
            if ($action !== 'merge' || $intoTagId === null || $intoTagId === $tagId) {
                throw new \RuntimeException('RANGE_TAG_REVIEW_ACTION_INVALID', 422);
            }
            $into = $db->table('seo_range_tags')->where('id', $intoTagId)->where('industry_context_key', $tag->industry_context_key)->where('account_owner_id', $tag->account_owner_id)->first();
            if (! $into) {
                throw new \RuntimeException('RANGE_TAG_MERGE_OUT_OF_SCOPE', 422);
            }
            $moved = 0;
            foreach ($db->table('seo_range_tag_topics')->where('tag_id', $tagId)->get() as $rel) {
                $moved += $this->attachTopics((int) $intoTagId, [$rel->topic_key => (array) $rel], self::SOURCE_REVIEW);
            }
            foreach ($db->table('seo_keyword_range_tags')->where('tag_id', $tagId)->get() as $m) {
                $exists = $db->table('seo_keyword_range_tags')->where('site_id', $m->site_id)->where('keyword_id', $m->keyword_id)->where('tag_id', $intoTagId)->exists();
                if (! $exists) {
                    $db->table('seo_keyword_range_tags')->insert(['site_id' => $m->site_id, 'keyword_id' => $m->keyword_id, 'tag_id' => $intoTagId, 'source' => self::SOURCE_REVIEW, 'run_ref' => $m->run_ref, 'created_at' => now(), 'updated_at' => now()]);
                    $moved++;
                }
            }
            $db->table('seo_keyword_range_tags')->where('tag_id', $tagId)->delete();
            $db->table('seo_range_tag_topics')->where('tag_id', $tagId)->delete();
            $db->table('seo_range_tags')->where('id', $tagId)->delete();
            $intoNote = $into->review_note ? (json_decode((string) $into->review_note, true) ?: []) : [];
            $intoNote['aliases'] = array_values(array_unique(array_merge((array) ($intoNote['aliases'] ?? []), (array) ($note['aliases'] ?? []), [(string) $tag->label])));
            $db->table('seo_range_tags')->where('id', $intoTagId)->update(['review_note' => json_encode($intoNote, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);

            return ['tag_id' => $intoTagId, 'merged_from' => $tagId, 'relations_moved' => $moved];
        });
    }

    /**
     * Keyword ↔ Tag mapping for one website (idempotent). Tags outside the website's Industry/owner scope are refused.
     *
     * @param  list<int>  $tagIds
     * @return array{mapped: int, refused: list<int>}
     */
    public function mapKeyword(int $siteId, int $keywordId, array $tagIds, string $source = self::SOURCE_AUDIT, ?string $runRef = null): array
    {
        $this->assertReady();
        $scope = $this->scopeForSite($siteId);
        $tagIds = array_values(array_unique(array_filter(array_map('intval', $tagIds), static fn (int $v): bool => $v > 0)));
        $allowed = array_fill_keys(DB::connection(self::C)->table('seo_range_tags')->whereIn('id', $tagIds)
            ->where('industry_context_key', $scope['industry_context_key'])->where('account_owner_id', $scope['account_owner_id'])
            ->pluck('id')->map(static fn ($v): int => (int) $v)->all(), true);
        $mapped = 0;
        $refused = [];
        foreach ($tagIds as $tid) {
            if (! isset($allowed[$tid])) {
                $refused[] = $tid;

                continue;
            }
            $exists = DB::connection(self::C)->table('seo_keyword_range_tags')->where('site_id', $siteId)->where('keyword_id', $keywordId)->where('tag_id', $tid)->exists();
            if (! $exists) {
                DB::connection(self::C)->table('seo_keyword_range_tags')->insert(['site_id' => $siteId, 'keyword_id' => $keywordId, 'tag_id' => $tid,
                    'source' => mb_substr($source, 0, 24), 'run_ref' => $runRef !== null ? mb_substr($runRef, 0, 40) : null, 'created_at' => now(), 'updated_at' => now()]);
                $mapped++;
            }
        }

        return ['mapped' => $mapped, 'refused' => $refused];
    }

    /**
     * Skill Nodes of a keyword, traced (not stored): keyword → Tags (this website) → Catalog Topics → active catalog.
     *
     * @return list<array{node_id: string, catalog_topic_id: string, tag_id: int}>
     */
    public function skillNodesForKeyword(int $siteId, int $keywordId): array
    {
        if (! self::ready()) {
            return [];
        }
        $scope = $this->scopeForSite($siteId);
        $topicToNode = $this->catalogTopicIds($scope['industry_context_key'], $scope['account_owner_id']);
        $out = [];
        foreach (DB::connection(self::C)->table('seo_keyword_range_tags as kt')
            ->join('seo_range_tag_topics as tt', 'tt.tag_id', '=', 'kt.tag_id')
            ->where('kt.site_id', $siteId)->where('kt.keyword_id', $keywordId)->where('tt.topic_kind', 'catalog')
            ->get(['kt.tag_id', 'tt.catalog_topic_id']) as $r) {
            $node = $topicToNode[(string) $r->catalog_topic_id] ?? null;
            if ($node !== null) {
                $out[] = ['node_id' => $node, 'catalog_topic_id' => (string) $r->catalog_topic_id, 'tag_id' => (int) $r->tag_id];
            }
        }

        return $out;
    }

    /**
     * Compact Tag index for the Mapping context (P4): labels + Topic keys only — no Ideas, no Strategy text.
     *
     * @return list<array{id: int, label: string, topics: list<string>}>
     */
    public function tagIndexForSite(int $siteId, int $limit = 1500): array
    {
        if (! self::ready()) {
            return [];
        }
        $scope = $this->scopeForSite($siteId);
        $rows = DB::connection(self::C)->table('seo_range_tags as t')
            ->join('seo_range_tag_topics as tt', 'tt.tag_id', '=', 't.id')
            ->where('t.industry_context_key', $scope['industry_context_key'])->where('t.account_owner_id', $scope['account_owner_id'])
            ->where('t.state', self::STATE_ACTIVE)
            ->where(static fn ($q) => $q->where('tt.topic_kind', 'catalog')->orWhere('tt.site_id', $siteId))
            ->orderBy('t.id')->limit($limit * 4)->get(['t.id', 't.label', 'tt.topic_key']);
        $by = [];
        foreach ($rows as $r) {
            $by[(int) $r->id]['id'] = (int) $r->id;
            $by[(int) $r->id]['label'] = (string) $r->label;
            $by[(int) $r->id]['topics'][] = (string) $r->topic_key;
        }

        return array_slice(array_values($by), 0, $limit);
    }

    /** {@inheritDoc} QĐ-6: website Topics with at least one Tag relation. */
    public function protectedTopicIds(int $siteId, array $topicIds): array
    {
        if (! self::ready() || $siteId <= 0 || $topicIds === []) {
            return [];
        }

        return DB::connection(self::C)->table('seo_range_tag_topics')->where('topic_kind', 'website')->where('site_id', $siteId)
            ->whereIn('topic_id', array_map('intval', $topicIds))->distinct()->pluck('topic_id')->map(static fn ($v): int => (int) $v)->all();
    }

    /**
     * QĐ-1/QĐ-6: a new catalog revision may not drop a Catalog Topic that carries Tags (stable ids come from
     * mergeStableIds; a renamed-away or removed Topic would orphan its Tags).
     *
     * @param  list<array<string, mixed>>  $nodes
     */
    public function assertCatalogKeepsTaggedTopics(string $industryKey, int $ownerId, array $nodes): void
    {
        if (! self::ready()) {
            return;
        }
        $tagged = DB::connection(self::C)->table('seo_range_tag_topics as tt')->join('seo_range_tags as t', 't.id', '=', 'tt.tag_id')
            ->where('t.industry_context_key', $industryKey)->where('t.account_owner_id', $ownerId)->where('tt.topic_kind', 'catalog')
            ->distinct()->pluck('tt.catalog_topic_id')->map(static fn ($v): string => (string) $v)->all();
        if ($tagged === []) {
            return;
        }
        $present = [];
        foreach ($nodes as $n) {
            foreach ((array) ($n['topics'] ?? []) as $t) {
                if (is_array($t) && isset($t['id'])) {
                    $present[(string) $t['id']] = true;
                }
            }
        }
        $missing = array_values(array_filter($tagged, static fn (string $id): bool => ! isset($present[$id])));
        if ($missing !== []) {
            throw new \InvalidArgumentException('CATALOG_TOPIC_HAS_TAGS: the new revision drops Catalog Topics that carry Canonical Tags: '.implode(', ', array_slice($missing, 0, 20)));
        }
    }

    /**
     * catalog topic id => node id of the active catalog revision.
     *
     * @return array<string, string>
     */
    private function catalogTopicIds(string $industryKey, int $ownerId): array
    {
        $catalog = app(IndustrySkillCatalogService::class)->active($industryKey, $ownerId);
        $out = [];
        foreach ((array) ($catalog['nodes'] ?? []) as $n) {
            foreach ((array) ($n['topics'] ?? []) as $t) {
                if (is_array($t) && isset($t['id'])) {
                    $out[(string) $t['id']] = (string) ($n['id'] ?? '');
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $catalogTopics
     * @return array<string, mixed>|null
     */
    private function parseTopicKey(string $ref, string $industryKey, int $ownerId, array $catalogTopics): ?array
    {
        $ref = trim($ref);
        if (str_starts_with($ref, 'catalog:')) {
            $id = mb_substr(substr($ref, 8), 0, 120);

            return isset($catalogTopics[$id]) ? ['topic_key' => 'catalog:'.$id, 'topic_kind' => 'catalog', 'catalog_topic_id' => $id, 'site_id' => null, 'topic_id' => null] : null;
        }
        if (preg_match('/^site:([1-9]\d*):topic:([1-9]\d*)$/', $ref, $m) !== 1) {
            return null;
        }
        $siteId = (int) $m[1];
        $topicId = (int) $m[2];
        if ($this->onlySiteId !== null && $siteId !== $this->onlySiteId) {
            return null; // site-scoped action: another website's Topic is refused even inside the same owner scope
        }
        try {
            $scope = $this->scopeForSite($siteId);
        } catch (\RuntimeException) {
            return null;
        }
        if ($scope['industry_context_key'] !== $industryKey || $scope['account_owner_id'] !== $ownerId) {
            return null; // site isolation: a website outside this Industry/owner scope is never linked
        }
        if (! DB::connection(self::C)->table('seo_topics')->where('site_id', $siteId)->where('id', $topicId)->exists()) {
            return null;
        }

        return ['topic_key' => 'site:'.$siteId.':topic:'.$topicId, 'topic_kind' => 'website', 'catalog_topic_id' => null, 'site_id' => $siteId, 'topic_id' => $topicId];
    }

    /** @param  array<string, array<string, mixed>>  $topics */
    private function attachTopics(int $tagId, array $topics, string $source): int
    {
        $n = 0;
        foreach ($topics as $key => $t) {
            $exists = DB::connection(self::C)->table('seo_range_tag_topics')->where('tag_id', $tagId)->where('topic_key', $key)->exists();
            if ($exists) {
                continue;
            }
            DB::connection(self::C)->table('seo_range_tag_topics')->insert([
                'tag_id' => $tagId, 'topic_key' => (string) $key, 'topic_kind' => (string) $t['topic_kind'],
                'catalog_topic_id' => $t['catalog_topic_id'] ?? null, 'site_id' => $t['site_id'] ?? null, 'topic_id' => $t['topic_id'] ?? null,
                'source' => $source, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $n++;
        }

        return $n;
    }

    private function assertReady(): void
    {
        if (! self::ready()) {
            throw new \RuntimeException('RANGE_TAGS_UNAVAILABLE: Canonical Tag tables are not migrated.', 503);
        }
    }
}
