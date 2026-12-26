<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Draft work breakdown for one month of an Owner-wide plan. Workflow (Owner rule): the Agent prepares the content,
 * ONE employee is responsible for each item and reviews/approves the Agent's draft. There is no separate writer /
 * reviewer split between staff. Each employee carries at most their monthly capacity (Settings, default 30); the
 * existing Project/Employee model holds: one monthly Content Project per employee, items from any website.
 * The draft also gives the topic cluster, priority, deadlines (Agent draft, staff review) and the cross-site topics.
 *
 * Read model only. It never creates Content Projects, tasks or reservations. The Owner approves the overall plan
 * and decides the exceptions; assignment stays a separate, explicit month action (PlanningAutomationService::deployMonth),
 * which follows the writer chosen here and skips items the Owner put on hold.
 *
 * build() is pure (arrays in, arrays out) so it can be tested and replayed on exported production data.
 */
final class PlanningWorkBreakdownService
{
    public const VERSION = 'planning-work-breakdown.v2';

    /** Agent prepares, the responsible employee reviews and approves. */
    public const WORKFLOW = 'agent_prepares_staff_reviews';

    /** Sources a duplicate assessment must cite (Prepare outputs + existing content). */
    public const ASSESSMENT_SOURCES = ['website_direction', 'master_strategy', 'keyword_foundation', 'inventory'];

    /** Days between "Agent draft due" and "staff review due". */
    public const REVIEW_DAYS = 2;

    /** Working days: ISO weekday 1 (Mon) … 6 (Sat). */
    public const WORKDAYS = [1, 2, 3, 4, 5, 6];

    /** Token-set similarity that counts as an overlapping topic on another website. */
    public const OVERLAP_JACCARD = 0.75;

    public const DECISIONS = ['recommended', 'keep_all', 'hold_all'];

    /** keep_site:<id>: the Owner names the responsible website (when evidence cannot). */
    public static function validDecision(mixed $value): bool
    {
        return is_string($value) && (in_array($value, self::DECISIONS, true) || preg_match('/^keep_site:[1-9]\d*$/', $value) === 1);
    }

    private const RELEVANCE_RANK = ['core' => 3, 'support' => 2, 'support_expertise' => 2, 'support_traffic' => 2, 'peripheral_valuable' => 1, 'peripheral' => 1];

    /**
     * Function words that never decide a topic. Only words that stay unambiguous after removing diacritics:
     * "in" (in ấn), "the" (thẻ), "do" (đỏ), "o" (ô), "tu" (tủ), "ve" (vé), "mot" (mốt) carry meaning and are kept.
     * Search-intent words (giá, rẻ, mua, cách…) are kept on purpose.
     */
    private const STOPWORDS = ['cho', 'va', 'cua', 'cac', 'nhung', 'voi', 'khi', 'trong', 'nhu', 'thi', 'and', 'for', 'of'];

    /**
     * @param  list<array<string, mixed>>  $items  ref, plan_ref, site_id, domain, kind, title, keyword, topic, search_volume, seo_score, urgency
     * @param  list<array<string, mixed>>  $writers capacity snapshot writers (id, name, remaining, counted)
     * @param  array<string, mixed>  $options month (YYYY-MM), today (Y-m-d), decisions, assessments (verified Agent
     *                                         duplicate assessments by exception key), review_days, pinned (item key →
     *                                         writer id already shown to the Owner), held_by (item key → key of the
     *                                         same topic already handed over on another website)
     * @return array<string, mixed>
     */
    public function build(array $items, array $writers, array $options): array
    {
        $month = (string) ($options['month'] ?? date('Y-m'));
        $today = (string) ($options['today'] ?? date('Y-m-d'));
        $decisions = (array) ($options['decisions'] ?? []);
        $assessments = (array) ($options['assessments'] ?? []);
        $reviewDays = max(0, (int) ($options['review_days'] ?? self::REVIEW_DAYS));

        $rows = [];
        foreach ($items as $raw) {
            $row = $this->normalizeItem($raw);
            if ($row !== null) {
                $rows[$row['key']] = $row;
            }
        }

        // 1. Clusters: Keyword Foundation topic when the keyword has one, otherwise the head of the phrase.
        foreach ($rows as $key => $row) {
            [$label, $source] = $this->cluster($row);
            $rows[$key]['cluster'] = $label;
            $rows[$key]['cluster_key'] = $row['site_id'].'|'.$this->fold($label);
            $rows[$key]['cluster_source'] = $source;
        }

        // 2. Cross-site duplicates and overlaps, then the Owner's decisions.
        $exceptions = $this->crossSite($rows, $decisions, $assessments);
        foreach ($exceptions as $ex) {
            foreach ($ex['items'] as $k) {
                $rows[$k]['exception_keys'][] = $ex['key'];
            }
            foreach ((array) ($ex['held'] ?? []) as $k) {
                $rows[$k]['status'] = 'held';
            }
        }

        // The same topic was handed over for another website: this one stays on hold.
        $heldBy = array_intersect_key((array) ($options['held_by'] ?? []), $rows);
        if ($heldBy !== []) {
            $exceptions[] = [
                'key' => 'handoff:held', 'type' => 'handed_over_elsewhere', 'severity' => 'warning',
                'message' => count($heldBy).' mục tạm giữ vì cùng chủ đề đã giao ở website khác.',
                'items' => array_keys($heldBy), 'recommendation' => 'Giữ trong kế hoạch, không giao trùng.',
                'decision' => null, 'decision_required' => false,
            ];
            foreach (array_keys($heldBy) as $k) {
                $rows[$k]['exception_keys'][] = 'handoff:held';
                $rows[$k]['status'] = 'held';
            }
        }

        // 3. Priority inside each website and kind.
        $rows = $this->prioritize($rows);

        // 4. Writers by cluster, with site affinity.
        // Each employee reviews at most `remaining` articles this month, split by kind along Settings
        // (30 at 80/20 → 24 new + 6 optimise). A kind's unused share is never given to the other kind.
        $capacity = [];
        $kindCapacity = ['new' => [], 'rewrite' => []];
        $names = [];
        foreach ($writers as $w) {
            if (($w['counted'] ?? false) === true && (int) ($w['remaining'] ?? 0) > 0) {
                $id = (int) $w['id'];
                $capacity[$id] = (int) $w['remaining'];
                $kindCapacity['new'][$id] = min($capacity[$id], max(0, (int) ($w['remaining_new'] ?? $w['remaining'])));
                $kindCapacity['rewrite'][$id] = min($capacity[$id], max(0, (int) ($w['remaining_rewrite'] ?? $w['remaining'])));
                $names[$id] = (string) ($w['name'] ?? ('Writer '.$w['id']));
            }
        }
        $startCapacity = $capacity;
        $writerSites = [];
        $groups = [];
        // Part of the month was handed over: the other items keep the writer the Owner saw, while that writer has room.
        foreach ((array) ($options['pinned'] ?? []) as $key => $writerId) {
            $row = $rows[$key] ?? null;
            $writerId = (int) $writerId;
            if ($row === null || $row['status'] !== 'planned' || min($capacity[$writerId] ?? 0, $kindCapacity[$row['kind']][$writerId] ?? 0) <= 0) {
                continue;
            }
            $rows[$key]['writer_id'] = $writerId;
            $capacity[$writerId]--;
            $kindCapacity[$row['kind']][$writerId]--;
            $writerSites[$writerId][$row['site_id']] = ($writerSites[$writerId][$row['site_id']] ?? 0) + 1;
        }
        foreach ($rows as $key => $row) {
            if ($row['status'] === 'planned' && $row['writer_id'] === null) {
                $groups[$row['cluster_key'].'|'.$row['kind']][] = $key;
            }
        }
        uasort($groups, function (array $a, array $b) use ($rows): int {
            $score = static fn (array $keys): array => [
                min(array_map(static fn (string $k): int => $rows[$k]['priority_rank'], $keys)),
                -count($keys),
            ];

            return $score($a) <=> $score($b);
        });
        foreach ($groups as $clusterKey => $keys) {
            usort($keys, static fn (string $a, string $b): int => [$rows[$a]['priority_rank'], $a] <=> [$rows[$b]['priority_rank'], $b]);
            $siteId = $rows[$keys[0]]['site_id'];
            $kind = $rows[$keys[0]]['kind'];
            while ($keys !== []) {
                $room = [];
                foreach ($capacity as $id => $left) {
                    $room[$id] = min($left, (int) ($kindCapacity[$kind][$id] ?? 0));
                }
                $writerId = $this->pickWriter($room, $writerSites, $siteId, count($keys));
                if ($writerId === null) {
                    foreach ($keys as $k) {
                        $rows[$k]['status'] = 'unplaced';
                    }
                    break;
                }
                $take = array_splice($keys, 0, $room[$writerId]);
                foreach ($take as $k) {
                    $rows[$k]['writer_id'] = $writerId;
                }
                $capacity[$writerId] -= count($take);
                $kindCapacity[$kind][$writerId] -= count($take);
                $writerSites[$writerId][$siteId] = ($writerSites[$writerId][$siteId] ?? 0) + count($take);
            }
        }

        // 5. One responsible employee per item: the Agent prepares the draft, that employee reviews and approves it.
        $byWriter = [];
        foreach ($rows as $key => $row) {
            if ($row['writer_id'] !== null) {
                $byWriter[$row['writer_id']][] = $key;
                $rows[$key]['staff_id'] = $row['writer_id'];
            }
        }
        ksort($byWriter);

        // 6. Deadlines: P1 first, Agent drafts spread over the working days; the employee reviews a few days later.
        $days = $this->workdays($month, $today);
        foreach ($byWriter as $writerId => $keys) {
            usort($keys, static fn (string $a, string $b): int => [$rows[$a]['priority_rank'], $rows[$a]['cluster_key'], $a] <=> [$rows[$b]['priority_rank'], $rows[$b]['cluster_key'], $b]);
            $prepareDays = count($days) > $reviewDays ? array_slice($days, 0, count($days) - $reviewDays) : $days;
            $n = count($keys);
            foreach ($keys as $i => $k) {
                if ($prepareDays === []) {
                    break;
                }
                $slot = min(count($prepareDays) - 1, (int) floor(($i + 1) * count($prepareDays) / max(1, $n)) - 1);
                $slot = max(0, $slot);
                $reviewIndex = (int) array_search($prepareDays[$slot], $days, true);
                $reviewAt = min(count($days) - 1, $reviewIndex + $reviewDays);
                // The employee reviews after the Agent draft: never the same day when an earlier working day exists.
                if ($reviewAt === $reviewIndex && $reviewIndex > 0 && $reviewDays > 0) {
                    $reviewIndex--;
                }
                $rows[$k]['prepare_due'] = $days[$reviewIndex];
                $rows[$k]['review_due'] = $days[$reviewAt];
            }
        }

        // 7. Exceptions from capacity and staffing.
        $unplaced = array_keys(array_filter($rows, static fn (array $r): bool => $r['status'] === 'unplaced'));
        if ($unplaced !== []) {
            $exceptions[] = [
                'key' => 'capacity:unplaced',
                'type' => 'capacity_shortage',
                'severity' => 'warning',
                'message' => count($unplaced).' mục vượt năng lực còn lại của nhân viên trong tháng.',
                'items' => $unplaced,
                'recommendation' => 'Giảm sản lượng tháng này, tăng capacity hoặc dời sang tháng sau.',
                'decision' => null,
                'decision_required' => false,
            ];
            foreach ($unplaced as $k) {
                $rows[$k]['exception_keys'][] = 'capacity:unplaced';
            }
        }
        $planned = array_filter($rows, static fn (array $r): bool => $r['status'] === 'planned');
        $noSignal = array_keys(array_filter($planned, static fn (array $r): bool => ($r['score'] === null || $r['score'] <= 0) && (($r['kind'] === 'new' && $r['search_volume'] === null) || ($r['kind'] === 'rewrite' && $r['seo_score'] === null))));
        if ($planned !== [] && count($noSignal) * 2 >= count($planned)) {
            $exceptions[] = [
                'key' => 'priority:no_signal',
                'type' => 'priority_signal_missing',
                'severity' => 'warning',
                'message' => count($noSignal).'/'.count($planned).' mục chưa có tín hiệu ưu tiên (Keyword Foundation, Master Strategy, GSC, volume hoặc SEO Score): mức ưu tiên chưa phản ánh dữ liệu.',
                'items' => [],
                'recommendation' => 'Hoàn tất Keyword Foundation / Master Strategy, đồng bộ GSC và chấm SEO Score bài cũ trước khi dựa vào P1/P2/P3.',
                'decision' => null,
                'decision_required' => false,
            ];
        }
        if ($startCapacity === [] && $rows !== []) {
            $exceptions[] = [
                'key' => 'capacity:no_writer',
                'type' => 'no_writer_capacity',
                'severity' => 'blocking',
                'message' => 'Không có nhân viên nào còn năng lực trong tháng (hoặc không đọc được capacity đã dùng).',
                'items' => [],
                'recommendation' => 'Kiểm tra cấu hình năng lực nhân viên.',
                'decision' => null,
                'decision_required' => false,
            ];
        }

        return $this->present($rows, $exceptions, $startCapacity, $names, $month, $days);
    }

    /**
     * Items of the session's current revision that the month still needs, in the same order deployMonth uses.
     *
     * @param  list<array<string, mixed>>  $plans  [plan_ref, items: list<item rows>]
     * @param  array<int, array<string, int>>  $need  site => kind => count still to assign this month
     * @param  array<int, string>  $domains
     * @return list<array<string, mixed>>
     */
    public function selectMonthItems(array $plans, array $need, array $domains): array
    {
        $out = [];
        foreach ($plans as $plan) {
            foreach ((array) $plan['items'] as $item) {
                $siteId = (int) $item['site_id'];
                $kind = (string) $item['kind'];
                if (! empty($item['task_id']) || ! in_array($item['state'], ['candidate', 'idea'], true)) {
                    continue;
                }
                if (($need[$siteId][$kind] ?? 0) <= 0) {
                    continue;
                }
                $need[$siteId][$kind]--;
                $original = (array) ($item['original'] ?? []);
                $proposal = (array) ($item['proposal'] ?? []);
                $out[] = [
                    'ref' => $item['object_type'].':'.$item['object_id'],
                    'plan_ref' => (string) $plan['plan_ref'],
                    'site_id' => $siteId,
                    'domain' => $domains[$siteId] ?? null,
                    'kind' => $kind,
                    'title' => (string) ($proposal['title'] ?? $original['title'] ?? $original['phrase'] ?? ''),
                    'keyword' => (string) ($proposal['primary_keyword'] ?? $original['phrase'] ?? $original['focus_keyword'] ?? ''),
                    'topic' => $item['topic'] ?? null,
                    'search_volume' => isset($original['search_volume']) && is_numeric($original['search_volume']) ? (int) $original['search_volume'] : null,
                    'seo_score' => isset($original['seo_score']) && is_numeric($original['seo_score']) ? (float) $original['seo_score'] : null,
                    'urgency' => isset($item['urgency']) ? (int) $item['urgency'] : null,
                    'score' => isset($original['score']) && is_numeric($original['score']) ? (float) $original['score'] : null,
                    'signals' => is_array($original['signals'] ?? null) ? $original['signals'] : null,
                    'existing_sites' => array_values(array_map('intval', (array) ($item['existing_sites'] ?? []))),
                ];
            }
        }

        return $out;
    }

    /**
     * Keyword Foundation topic names for keyword ids of one website (seo_topic_keywords → seo_topics).
     *
     * @param  list<int>  $keywordIds
     * @return array<int, string>
     */
    public function topicsForKeywords(int $siteId, array $keywordIds): array
    {
        $keywordIds = array_values(array_unique(array_filter(array_map('intval', $keywordIds))));
        if ($keywordIds === []) {
            return [];
        }
        try {
            $schema = Schema::connection('omi_seo_ai');
            if (! $schema->hasTable('seo_topic_keywords') || ! $schema->hasTable('seo_topics')) {
                return [];
            }
            $out = [];
            foreach (array_chunk($keywordIds, 500) as $chunk) {
                $rows = DB::connection('omi_seo_ai')->table('seo_topic_keywords as tk')
                    ->join('seo_topics as t', 't.id', '=', 'tk.topic_id')
                    ->where('tk.site_id', $siteId)
                    ->whereIn('tk.keyword_id', $chunk)
                    ->orderByDesc('tk.is_seed')
                    ->orderBy('tk.id')
                    ->get(['tk.keyword_id', 't.name']);
                foreach ($rows as $r) {
                    $out[(int) $r->keyword_id] ??= (string) $r->name;
                }
            }

            return $out;
        } catch (\Throwable $e) {
            Log::warning('planning.work_breakdown.topics_failed', ['site_id' => $siteId, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Topic cluster of plan items, by the same rule as the staff plan: Keyword Foundation topic, else head of phrase.
     *
     * @param  list<array<string, mixed>>  $items  id, site_id, kind, object_type, object_id, original, proposal
     * @return array<int, array{cluster: string, cluster_source: string}>
     */
    public function clusterLabels(array $items): array
    {
        $ids = [];
        foreach ($items as $it) {
            if ($it['object_type'] === 'keyword') {
                $ids[(int) $it['site_id']][] = (int) $it['object_id'];
            }
        }
        $topics = [];
        foreach ($ids as $siteId => $keywordIds) {
            $topics[$siteId] = $this->topicsForKeywords($siteId, $keywordIds);
        }
        $out = [];
        foreach ($items as $it) {
            $original = (array) ($it['original'] ?? []);
            [$label, $source] = $this->cluster([
                'topic' => $it['object_type'] === 'keyword' ? ($topics[(int) $it['site_id']][(int) $it['object_id']] ?? null) : null,
                'keyword' => trim((string) ($original['phrase'] ?? $original['focus_keyword'] ?? '')),
                'title' => trim((string) ($original['title'] ?? '')),
            ]);
            if ($source === 'phrase_head') {
                $label = $this->withDiacritics($label, ($original['phrase'] ?? '').' '.($original['focus_keyword'] ?? '').' '.($original['title'] ?? ''));
            }
            $out[(int) $it['id']] = ['cluster' => $label, 'cluster_source' => $source];
        }

        return $out;
    }

    /** Display form of a folded label: each word as it is written in the source text ("ky thuat" → "Kỹ thuật"). */
    private function withDiacritics(string $label, string $text): string
    {
        $words = [];
        foreach (preg_split('/[^\p{L}\p{N}\p{M}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $key = $this->fold($word);
            if (! isset($words[$key]) || $words[$key] === $key) {
                $words[$key] = $word;
            }
        }
        $label = implode(' ', array_map(static fn (string $t): string => $words[$t] ?? $t, explode(' ', $label)));

        return mb_strtoupper(mb_substr($label, 0, 1)).mb_substr($label, 1);
    }

    /** Normalised token set: lowercase, no diacritics, no punctuation, no function words. */
    public function tokens(string $text): array
    {
        $folded = $this->fold($text);
        $parts = preg_split('/[^a-z0-9]+/', $folded, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $parts = array_values(array_filter($parts, static fn (string $t): bool => ! in_array($t, self::STOPWORDS, true)));

        return array_values(array_unique($parts));
    }

    private function fold(string $text): string
    {
        $text = str_replace(['đ', 'Đ'], 'd', $text);

        return mb_strtolower(trim(Str::ascii($text)));
    }

    /** @return array<string, mixed>|null */
    private function normalizeItem(array $raw): ?array
    {
        $siteId = (int) ($raw['site_id'] ?? 0);
        $ref = (string) ($raw['ref'] ?? '');
        if ($siteId <= 0 || $ref === '') {
            return null;
        }
        $kind = ($raw['kind'] ?? '') === 'rewrite' ? 'rewrite' : 'new';
        $keyword = trim((string) ($raw['keyword'] ?? ''));
        $title = trim((string) ($raw['title'] ?? ''));

        return [
            'key' => $siteId.':'.$ref,
            'ref' => $ref,
            'plan_ref' => $raw['plan_ref'] ?? null,
            'site_id' => $siteId,
            'domain' => $raw['domain'] ?? null,
            'kind' => $kind,
            'title' => $title !== '' ? $title : $keyword,
            'keyword' => $keyword !== '' ? $keyword : $title,
            'topic' => isset($raw['topic']) && trim((string) $raw['topic']) !== '' ? trim((string) $raw['topic']) : null,
            'search_volume' => isset($raw['search_volume']) && is_numeric($raw['search_volume']) ? (int) $raw['search_volume'] : null,
            'seo_score' => isset($raw['seo_score']) && is_numeric($raw['seo_score']) ? (float) $raw['seo_score'] : null,
            'urgency' => isset($raw['urgency']) && is_numeric($raw['urgency']) ? (int) $raw['urgency'] : null,
            'score' => isset($raw['score']) && is_numeric($raw['score']) ? (float) $raw['score'] : null,
            'signals' => is_array($raw['signals'] ?? null) ? $raw['signals'] : [],
            'existing_sites' => array_values(array_unique(array_map('intval', (array) ($raw['existing_sites'] ?? [])))),
            'status' => 'planned',
            'writer_id' => null,
            'staff_id' => null,
            'prepare_due' => null,
            'review_due' => null,
            'priority' => 'P3',
            'priority_rank' => 3,
            'priority_reason' => null,
            'exception_keys' => [],
        ];
    }

    /** @return array{0: string, 1: string} */
    private function cluster(array $row): array
    {
        if ($row['topic'] !== null) {
            return [$row['topic'], 'keyword_foundation_topic'];
        }
        $tokens = $this->tokens($row['keyword'] !== '' ? $row['keyword'] : $row['title']);
        if ($tokens === []) {
            return ['Khác', 'none'];
        }

        return [implode(' ', array_slice($tokens, 0, 2)), 'phrase_head'];
    }

    /**
     * Same normalised phrase and same intent on two or more websites → duplicate. The responsible website comes from
     * evidence (existing content, GSC, Keyword Foundation, Master Strategy, volume) or from a verified Agent
     * assessment (Website Direction, Master Strategy, Keyword Foundation and inventory refs it really read). With a
     * basis the duplicate is resolved without the Owner (who may still override); without one the Owner decides.
     * Never by website ID, never forced: an Agent that finds no basis leaves the decision to the Owner.
     * Similar phrase (Jaccard ≥ OVERLAP_JACCARD, 3+ tokens) on another website → overlap (warning).
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $decisions
     * @return list<array<string, mixed>>
     */
    private function crossSite(array $rows, array $decisions, array $assessments = []): array
    {
        $sig = [];
        $tok = [];
        foreach ($rows as $key => $row) {
            $tokens = $this->tokens($row['keyword']);
            sort($tokens);
            $tok[$key] = $tokens;
            if ($tokens !== []) {
                $sig[implode(' ', $tokens)][] = $key;
            }
        }
        $out = [];
        $inDuplicate = [];
        ksort($sig);
        foreach ($sig as $signature => $keys) {
            $sites = array_values(array_unique(array_map(static fn (string $k): int => $rows[$k]['site_id'], $keys)));
            if (count($sites) < 2) {
                continue;
            }
            foreach ($keys as $k) {
                $inDuplicate[$k] = true;
            }
            $profiles = [];
            foreach ($keys as $k) {
                $profiles[$k] = $this->intentProfile($rows[$k]);
            }
            $label = $rows[$keys[0]]['keyword'];
            $differs = $this->profilesDiffer($profiles);
            if ($differs !== null) {
                // Same words, different search intent or customer group: not a duplicate, nothing is held.
                $out[] = [
                    'key' => 'intent:'.substr(sha1($signature), 0, 12),
                    'type' => 'cross_site_same_keyword_different_intent',
                    'severity' => 'warning',
                    'message' => 'Cùng từ khóa "'.$label.'" trên '.count($sites).' website nhưng khác '.$differs.': không coi là trùng.',
                    'items' => $keys,
                    'sites' => $sites,
                    'profiles' => $profiles,
                    'recommendation' => 'Giữ cả hai, viết đúng góc của từng website.',
                    'decision' => null,
                    'decision_required' => false,
                ];

                continue;
            }
            [$keep, $evidence] = $this->responsibleSite($rows, $keys);
            $exKey = 'dup:'.substr(sha1($signature), 0, 12);
            // Search volume alone says how much demand there is, not which website owns the topic: a recommendation
            // only (the Agent or the Owner decides). Existing content, GSC, Keyword Foundation, Master Strategy decide.
            $basis = $keep !== null ? (($evidence[$keep]['reason_code'] ?? null) === 'search_volume' ? 'weak' : 'evidence') : null;
            $agent = is_array($assessments[$exKey] ?? null) ? $assessments[$exKey] : null;
            $agentDecision = $agent !== null ? (string) ($agent['decision'] ?? '') : '';
            $agentKeepAll = false;
            if ($basis !== 'evidence' && $agent !== null && str_starts_with($agentDecision, 'keep_site:')) {
                $agentSite = (int) substr($agentDecision, 10);
                foreach ($keys as $k) {
                    if ($rows[$k]['site_id'] === $agentSite) {
                        $keep = $k;
                        $basis = 'agent';
                        $evidence[$k]['reason'] = 'Agent: '.mb_substr((string) ($agent['reason'] ?? ''), 0, 300);
                        break;
                    }
                }
            } elseif ($basis !== 'evidence' && $agentDecision === 'keep_all') {
                $keep = null;
                $agentKeepAll = true;
                $basis = 'agent';
            }
            $ownerDecision = $decisions[$exKey] ?? null;
            $ownerDecision = self::validDecision($ownerDecision) ? $ownerDecision : null;
            if ($ownerDecision === 'recommended' && $keep === null) {
                $ownerDecision = null; // nothing to recommend without a basis
            }
            if (is_string($ownerDecision) && str_starts_with($ownerDecision, 'keep_site:') && ! in_array((int) substr($ownerDecision, 10), $sites, true)) {
                $ownerDecision = null;
            }
            // With a basis the duplicate is resolved without the Owner; the Owner's own decision always wins.
            $resolved = in_array($basis, ['evidence', 'agent'], true);
            $decision = $ownerDecision ?? ($resolved && $keep !== null ? 'recommended' : ($agentKeepAll ? 'keep_all' : null));
            $decisionSource = $ownerDecision !== null ? 'owner' : ($decision !== null ? $basis : null);
            if (is_string($decision) && str_starts_with($decision, 'keep_site:') && ! in_array((int) substr($decision, 10), $sites, true)) {
                $decision = null;
            }
            $keepSite = match (true) {
                $decision === 'recommended' && $keep !== null => $rows[$keep]['site_id'],
                is_string($decision) && str_starts_with($decision, 'keep_site:') => (int) substr($decision, 10),
                default => null,
            };
            $held = match (true) {
                $keepSite !== null => array_values(array_filter($keys, static fn (string $k): bool => $rows[$k]['site_id'] !== $keepSite)),
                $decision === 'hold_all' => $keys,
                default => [],
            };
            $insufficient = $agent !== null && $agentDecision === 'insufficient';
            $out[] = [
                'key' => $exKey,
                'type' => 'cross_site_duplicate',
                'severity' => 'blocking',
                'message' => 'Cùng chủ đề và cùng ý định "'.$label.'" trên '.count($sites).' website.',
                'topic' => $label,
                'items' => $keys,
                'sites' => $sites,
                'profiles' => $profiles,
                'evidence' => $evidence,
                'recommendation' => match (true) {
                    $basis === 'weak' => 'Gợi ý '.($rows[$keep]['domain'] ?? ('site '.$rows[$keep]['site_id'])).' chỉ dựa trên search volume, chưa đủ căn cứ: Agent đánh giá theo Website Direction, Master Strategy, Keyword Foundation và kho bài, hoặc Owner chọn.',
                    $keep !== null => 'Website phụ trách: '.($rows[$keep]['domain'] ?? ('site '.$rows[$keep]['site_id'])).' ('.$evidence[$keep]['reason'].'). Tạm giữ ở website khác.',
                    $agentKeepAll => 'Agent: giữ cả hai, mỗi website một góc ('.mb_substr((string) ($agent['reason'] ?? ''), 0, 300).').',
                    $insufficient => 'Agent đã đối chiếu Website Direction, Master Strategy, Keyword Foundation và kho bài nhưng chưa đủ căn cứ ('.mb_substr((string) ($agent['reason'] ?? ''), 0, 300).'): Owner chọn website, giữ cả hai hoặc tạm giữ.',
                    default => 'Chưa đủ căn cứ (bài đã có, GSC, Keyword Foundation, Master Strategy, Website Direction) để chọn website phụ trách: Owner chọn website, giữ cả hai hoặc tạm giữ.',
                },
                'recommended_keep' => $keep,
                'basis' => $basis,
                'agent_assessment' => $agent !== null ? array_intersect_key($agent, array_flip(['decision', 'reason', 'basis', 'run_id', 'assessed_at'])) : null,
                'options' => array_values(array_merge($keep !== null ? ['recommended'] : [], array_map(static fn (int $id): string => 'keep_site:'.$id, $sites), ['keep_all', 'hold_all'])),
                'decision' => $decision,
                'decision_source' => $decisionSource,
                // Owner action needed only when nothing (evidence, verified Agent assessment, Owner) gives a basis.
                'decision_required' => $decision === null,
                'decidable' => true,
                'held' => $held,
            ];
        }
        // Overlaps: compare only items that share a token, on different websites.
        $index = [];
        foreach ($tok as $key => $tokens) {
            if (count($tokens) < 3 || isset($inDuplicate[$key])) {
                continue;
            }
            foreach ($tokens as $t) {
                $index[$t][] = $key;
            }
        }
        $seen = [];
        $pairs = [];
        foreach ($index as $keys) {
            if (count($keys) > 400) {
                continue; // A token on almost every item says nothing about the topic.
            }
            $n = count($keys);
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    [$a, $b] = [$keys[$i], $keys[$j]];
                    if ($rows[$a]['site_id'] === $rows[$b]['site_id']) {
                        continue;
                    }
                    $pk = $a < $b ? $a.'|'.$b : $b.'|'.$a;
                    if (isset($seen[$pk])) {
                        continue;
                    }
                    $seen[$pk] = true;
                    $inter = count(array_intersect($tok[$a], $tok[$b]));
                    $union = count(array_unique(array_merge($tok[$a], $tok[$b])));
                    if ($union > 0 && $inter / $union >= self::OVERLAP_JACCARD) {
                        $pairs[] = [$a, $b, round($inter / $union, 2)];
                    }
                }
            }
        }
        usort($pairs, static fn (array $x, array $y): int => [$y[2], $x[0]] <=> [$x[2], $y[0]]);
        foreach (array_slice($pairs, 0, 200) as [$a, $b, $score]) {
            $out[] = [
                'key' => 'overlap:'.substr(sha1($a.'|'.$b), 0, 12),
                'type' => 'cross_site_overlap',
                'severity' => 'warning',
                'message' => 'Chủ đề gần giống giữa hai website: "'.$rows[$a]['keyword'].'" và "'.$rows[$b]['keyword'].'".',
                'items' => [$a, $b],
                'sites' => [$rows[$a]['site_id'], $rows[$b]['site_id']],
                'similarity' => $score,
                'recommendation' => 'Viết theo góc khác nhau cho từng website (ý định tìm kiếm, sản phẩm, khu vực).',
                'decision' => null,
                'decision_required' => false,
            ];
        }

        return $out;
    }

    /**
     * Search intent, customer group and product focus of one item, from the signals that came with the candidate
     * (Keyword Foundation / site keyword classification, Master Strategy direction). Unknown stays null.
     *
     * @param  array<string, mixed>  $row
     * @return array{intent: ?string, audience: ?string, direction: ?string, topic: ?string, existing_content: bool}
     */
    private function intentProfile(array $row): array
    {
        $sig = (array) ($row['signals'] ?? []);
        $match = is_array($sig['strategy_match'] ?? null) ? $sig['strategy_match'] : [];
        $intent = is_string($sig['seo_intent'] ?? null) && ! in_array($sig['seo_intent'], ['', 'unknown'], true) ? $sig['seo_intent'] : null;
        $audience = is_string($match['audience'] ?? null) && trim($match['audience']) !== '' ? trim($match['audience']) : null;

        return [
            'intent' => $intent,
            'audience' => $audience,
            'direction' => is_string($match['name'] ?? null) ? $match['name'] : null,
            'topic' => $row['topic'],
            'existing_content' => $row['kind'] === 'rewrite' || in_array($row['site_id'], $row['existing_sites'], true),
        ];
    }

    /** @param array<string, array<string, mixed>> $profiles @return string|null what differs, when known on both sides */
    private function profilesDiffer(array $profiles): ?string
    {
        foreach (['intent' => 'ý định tìm kiếm', 'audience' => 'nhóm khách hàng'] as $field => $label) {
            $known = array_values(array_unique(array_filter(array_map(static fn (array $p): ?string => $p[$field] === null ? null : self::foldText((string) $p[$field]), $profiles))));
            $all = count(array_filter($profiles, static fn (array $p): bool => $p[$field] !== null)) === count($profiles);
            if ($all && count($known) > 1) {
                if ($field === 'audience' && ! $this->audiencesDistinct($known)) {
                    continue;
                }

                return $label;
            }
        }

        return null;
    }

    /** @param list<string> $folded */
    private function audiencesDistinct(array $folded): bool
    {
        $sets = array_map(static fn (string $a): array => array_unique(explode(' ', $a)), $folded);
        for ($i = 0; $i < count($sets); $i++) {
            for ($j = $i + 1; $j < count($sets); $j++) {
                $union = count(array_unique(array_merge($sets[$i], $sets[$j])));
                if ($union > 0 && count(array_intersect($sets[$i], $sets[$j])) / $union >= 0.5) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The website responsible for a duplicated topic, by evidence only: existing content, GSC impressions,
     * Keyword Foundation relevance, Master Strategy match, search volume. A tie at the top (or no evidence) → null.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @param  list<string>  $keys
     * @return array{0: ?string, 1: array<string, array<string, mixed>>}
     */
    private function responsibleSite(array $rows, array $keys): array
    {
        $evidence = [];
        $tuples = [];
        foreach ($keys as $k) {
            $r = $rows[$k];
            $sig = (array) ($r['signals'] ?? []);
            $existing = $r['kind'] === 'rewrite' || in_array($r['site_id'], $r['existing_sites'], true) ? 1 : 0;
            $gsc = (int) ($sig['gsc_impressions'] ?? 0);
            $rel = self::RELEVANCE_RANK[(string) ($sig['kf_relevance'] ?? '')] ?? 0;
            $ms = is_array($sig['strategy_match'] ?? null) ? 1 : 0;
            $vol = (int) ($r['search_volume'] ?? 0);
            $tuples[$k] = [$existing, $gsc, $rel, $ms, $vol];
            $evidence[$k] = ['site_id' => $r['site_id'], 'existing_content' => (bool) $existing, 'gsc_impressions' => $gsc, 'kf_relevance' => $sig['kf_relevance'] ?? null, 'strategy_match' => (bool) $ms, 'search_volume' => $r['search_volume'], 'reason' => null];
        }
        $order = $keys;
        usort($order, static fn (string $a, string $b): int => $tuples[$b] <=> $tuples[$a]);
        $top = $order[0];
        $second = $order[1] ?? null;
        if (array_sum($tuples[$top]) === 0 || ($second !== null && $tuples[$top] === $tuples[$second]) || ($second !== null && $rows[$top]['site_id'] === $rows[$second]['site_id'] && $tuples[$top] === $tuples[$second])) {
            return [null, $evidence];
        }
        $labels = ['đã có bài trên website này', 'GSC có lượt hiển thị cao hơn', 'Keyword Foundation xếp liên quan hơn', 'khớp Master Strategy', 'search volume cao hơn'];
        $codes = ['existing_content', 'gsc', 'keyword_foundation', 'master_strategy', 'search_volume'];
        foreach ($tuples[$top] as $i => $v) {
            if ($second === null || $v > $tuples[$second][$i]) {
                $evidence[$top]['reason'] = $labels[$i];
                $evidence[$top]['reason_code'] = $codes[$i];
                break;
            }
        }

        return [$top, $evidence];
    }

    private static function foldText(string $text): string
    {
        return PlanningCandidatePoolService::fold($text);
    }

    /**
     * NEW: top 20% search volume of the website → P1, next 40% → P2, rest or unknown → P3.
     * REWRITE: SEO Score < 50 → P1, < 70 → P2, otherwise P3; unknown score → P2 (old content not measured yet).
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return array<string, array<string, mixed>>
     */
    private function prioritize(array $rows): array
    {
        // Planning score (Keyword Foundation + Master Strategy + GSC + volume) when the candidate pool supplied it.
        $byScore = [];
        foreach ($rows as $key => $row) {
            if ($row['score'] !== null && $row['score'] > 0) {
                $byScore[$row['site_id'].':'.$row['kind']][] = $key;
            }
        }
        foreach ($byScore as $keys) {
            usort($keys, static fn (string $a, string $b): int => [-$rows[$a]['score'], $a] <=> [-$rows[$b]['score'], $b]);
            $n = count($keys);
            foreach ($keys as $i => $k) {
                $rows[$k]['priority_rank'] = $i < (int) ceil($n * 0.2) ? 1 : ($i < (int) ceil($n * 0.6) ? 2 : 3);
                $rows[$k]['priority_reason'] = implode('; ', array_slice((array) ($rows[$k]['signals']['why'] ?? []), 0, 3)).' (điểm '.$rows[$k]['score'].', hạng '.($i + 1).'/'.$n.')';
                $rows[$k]['scored'] = true;
            }
        }
        $bySite = [];
        foreach ($rows as $key => $row) {
            if ($row['kind'] === 'new' && $row['search_volume'] !== null && empty($row['scored'])) {
                $bySite[$row['site_id']][] = $key;
            }
        }
        foreach ($bySite as $keys) {
            usort($keys, static fn (string $a, string $b): int => [-$rows[$a]['search_volume'], $a] <=> [-$rows[$b]['search_volume'], $b]);
            $n = count($keys);
            foreach ($keys as $i => $k) {
                $p = $i < (int) ceil($n * 0.2) ? 1 : ($i < (int) ceil($n * 0.6) ? 2 : 3);
                $rows[$k]['priority_rank'] = $p;
                $rows[$k]['priority_reason'] = 'Search volume '.$rows[$k]['search_volume'].' (hạng '.($i + 1).'/'.$n.' của website)';
            }
        }
        foreach ($rows as $key => $row) {
            if (! empty($row['scored'])) {
                $rows[$key]['priority'] = 'P'.$rows[$key]['priority_rank'];
                unset($rows[$key]['scored']);

                continue;
            }
            if ($row['kind'] === 'new' && $row['search_volume'] === null) {
                $rows[$key]['priority_rank'] = 3;
                $rows[$key]['priority_reason'] = 'Chưa có search volume';
            }
            if ($row['kind'] === 'rewrite') {
                $score = $row['seo_score'];
                $rows[$key]['priority_rank'] = $score === null ? 2 : ($score < 50 ? 1 : ($score < 70 ? 2 : 3));
                $rows[$key]['priority_reason'] = $score === null ? 'Bài cũ chưa có SEO Score' : 'SEO Score '.$score;
            }
            $rows[$key]['priority'] = 'P'.$rows[$key]['priority_rank'];
        }

        return $rows;
    }

    /**
     * Writer for the next slice of a cluster: one already writing for this website if it has room,
     * otherwise the writer with the most room left (fewest websites on ties).
     *
     * @param  array<int, int>  $capacity
     * @param  array<int, array<int, int>>  $writerSites
     */
    private function pickWriter(array $capacity, array $writerSites, int $siteId, int $size): ?int
    {
        $best = null;
        $bestScore = null;
        foreach ($capacity as $id => $left) {
            if ($left <= 0) {
                continue;
            }
            $onSite = isset($writerSites[$id][$siteId]);
            $siteCount = count($writerSites[$id] ?? []);
            // Lower is better: on this site and fits whole cluster, then most room, then fewest sites, then id.
            $score = [$onSite && $left >= $size ? 0 : 1, -$left, $siteCount, $id];
            if ($bestScore === null || $score < $bestScore) {
                $best = $id;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /** @return list<string> working days of the month from today (inclusive) */
    private function workdays(string $month, string $today): array
    {
        $start = new \DateTimeImmutable($month.'-01');
        $end = $start->modify('last day of this month');
        $from = $today > $start->format('Y-m-d') && $today <= $end->format('Y-m-d') ? new \DateTimeImmutable($today) : $start;
        $days = [];
        for ($d = $from; $d <= $end; $d = $d->modify('+1 day')) {
            if (in_array((int) $d->format('N'), self::WORKDAYS, true)) {
                $days[] = $d->format('Y-m-d');
            }
        }

        return $days !== [] ? $days : [$end->format('Y-m-d')];
    }

    /**
     * @param  array<string, array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $exceptions
     * @param  array<int, int>  $capacity
     * @param  array<int, string>  $names
     * @param  list<string>  $days
     * @return array<string, mixed>
     */
    private function present(array $rows, array $exceptions, array $capacity, array $names, string $month, array $days): array
    {
        $writers = [];
        foreach ($capacity as $id => $cap) {
            $mine = array_filter($rows, static fn (array $r): bool => $r['writer_id'] === $id);
            $sites = array_values(array_unique(array_map(static fn (array $r): int => $r['site_id'], $mine)));
            sort($sites);
            $writers[] = [
                'id' => $id,
                'name' => $names[$id] ?? ('Writer '.$id),
                'capacity_remaining' => $cap,
                'assigned' => count($mine),
                'new' => count(array_filter($mine, static fn (array $r): bool => $r['kind'] === 'new')),
                'rewrite' => count(array_filter($mine, static fn (array $r): bool => $r['kind'] === 'rewrite')),
                'p1' => count(array_filter($mine, static fn (array $r): bool => $r['priority'] === 'P1')),
                'sites' => $sites,
                'clusters' => count(array_unique(array_map(static fn (array $r): string => $r['cluster_key'], $mine))),
                'load_percent' => $cap > 0 ? (int) round(count($mine) * 100 / $cap) : null,
                'last_review_due' => $mine === [] ? null : max(array_map(static fn (array $r): string => (string) $r['review_due'], $mine)),
            ];
        }
        $sites = [];
        $clusters = [];
        foreach ($rows as $r) {
            $sid = $r['site_id'];
            $sites[$sid] ??= ['site_id' => $sid, 'domain' => $r['domain'], 'new' => 0, 'rewrite' => 0, 'held' => 0, 'unplaced' => 0, 'clusters' => 0];
            if ($r['status'] === 'held') {
                $sites[$sid]['held']++;
            } elseif ($r['status'] === 'unplaced') {
                $sites[$sid]['unplaced']++;
            } else {
                $sites[$sid][$r['kind']]++;
            }
            $ck = $r['cluster_key'];
            $clusters[$ck] ??= ['key' => $ck, 'site_id' => $sid, 'domain' => $r['domain'], 'label' => $r['cluster'], 'source' => $r['cluster_source'], 'new' => 0, 'rewrite' => 0, 'p1' => 0, 'writers' => []];
            if ($r['status'] === 'planned') {
                $clusters[$ck][$r['kind']]++;
                $clusters[$ck]['p1'] += $r['priority'] === 'P1' ? 1 : 0;
                if ($r['writer_id'] !== null) {
                    $clusters[$ck]['writers'][$r['writer_id']] = true;
                }
            }
        }
        foreach ($clusters as $ck => $c) {
            $clusters[$ck]['writers'] = array_keys($c['writers']);
            $sites[$c['site_id']]['clusters']++;
        }
        ksort($sites);
        uasort($clusters, static fn (array $a, array $b): int => [$a['site_id'], -($a['new'] + $a['rewrite'])] <=> [$b['site_id'], -($b['new'] + $b['rewrite'])]);
        $items = array_map(static function (array $r): array {
            unset($r['priority_rank']);

            return $r;
        }, array_values($rows));
        usort($items, static fn (array $a, array $b): int => [$a['site_id'], $a['cluster_key'], $a['priority'], $a['key']] <=> [$b['site_id'], $b['cluster_key'], $b['priority'], $b['key']]);
        $exceptions = array_map(static function (array $e): array {
            unset($e['held']);

            return $e;
        }, $exceptions);
        $open = count(array_filter($exceptions, static fn (array $e): bool => $e['severity'] === 'blocking' && (($e['decidable'] ?? $e['decision_required']) ? $e['decision'] === null : true)));
        $count = static fn (callable $f): int => count(array_filter($rows, $f));

        return [
            'version' => self::VERSION,
            'month' => $month,
            'draft' => true,
            'workflow' => self::WORKFLOW,
            'creates_projects' => false,
            'assigns_staff' => false,
            'workdays' => ['first' => $days[0] ?? null, 'last' => $days[count($days) - 1] ?? null, 'count' => count($days), 'review_days' => self::REVIEW_DAYS],
            'totals' => [
                'items' => count($rows),
                'planned' => $count(static fn (array $r): bool => $r['status'] === 'planned'),
                'new' => $count(static fn (array $r): bool => $r['status'] === 'planned' && $r['kind'] === 'new'),
                'rewrite' => $count(static fn (array $r): bool => $r['status'] === 'planned' && $r['kind'] === 'rewrite'),
                'held' => $count(static fn (array $r): bool => $r['status'] === 'held'),
                'unplaced' => $count(static fn (array $r): bool => $r['status'] === 'unplaced'),
                'p1' => $count(static fn (array $r): bool => $r['status'] === 'planned' && $r['priority'] === 'P1'),
                'p2' => $count(static fn (array $r): bool => $r['status'] === 'planned' && $r['priority'] === 'P2'),
                'p3' => $count(static fn (array $r): bool => $r['status'] === 'planned' && $r['priority'] === 'P3'),
                'clusters' => count($clusters),
                'clusters_from_foundation' => count(array_filter($clusters, static fn (array $c): bool => $c['source'] === 'keyword_foundation_topic')),
                'writers_used' => count(array_filter($writers, static fn (array $w): bool => $w['assigned'] > 0)),
                'writers_available' => count($writers),
            ],
            'writers' => $writers,
            'sites' => array_values($sites),
            'clusters' => array_values($clusters),
            'items' => $items,
            'exceptions' => $exceptions,
            'owner_review' => [
                'blocking_open' => $open,
                'decisions_open' => count(array_filter($exceptions, static fn (array $e): bool => $e['decision_required'] && $e['decision'] === null)),
                'resolved_by_evidence' => count(array_filter($exceptions, static fn (array $e): bool => ($e['decision_source'] ?? null) === 'evidence')),
                'resolved_by_agent' => count(array_filter($exceptions, static fn (array $e): bool => ($e['decision_source'] ?? null) === 'agent')),
                'warnings' => count(array_filter($exceptions, static fn (array $e): bool => $e['severity'] === 'warning')),
                'ready_to_assign' => $open === 0,
            ],
        ];
    }
}
