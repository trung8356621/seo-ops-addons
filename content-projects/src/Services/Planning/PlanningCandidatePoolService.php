<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanCandidateService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationCaseStudyDetector;
use Omnichannel\Addons\ContentProjects\Services\Foundation\MasterStrategyService;

/**
 * Planning candidate pool of one website: the FULL eligible range (keyset pages, not the first 30), ranked by
 * Keyword Foundation, Master Strategy and GSC, with navigational, junk, off-direction and case-study objects
 * removed WITH their reason. Paid search volume is a bonus signal, never required.
 *
 * Read only: no reservation, no plan item, no assessment write.
 */
final class PlanningCandidatePoolService
{
    public const VERSION = 'planning-candidate-pool.v1';

    /** Hard stop per site and kind so one huge inventory cannot stall a request; reported as truncated. */
    public const MAX_SCAN = 20000;

    private const PAGE = 500;

    private const GSC_DAYS = 90;

    /** Keyword Foundation relevance → score. junk / off_strategy are exclusions, not scores. */
    private const RELEVANCE_SCORE = [
        'core' => 40, 'support' => 28, 'support_expertise' => 24, 'support_traffic' => 22,
        'peripheral_valuable' => 12, 'peripheral' => 6,
    ];

    private const EXCLUDE_RELEVANCE = ['junk', 'off_strategy'];

    private const EXCLUDE_ZONES = ['outside'];

    private const EXCLUDE_PHRASE_KINDS = ['brand_entity', 'url_domain', 'noise', 'sentence'];

    private const EXCLUDE_QUALITY = ['CTA_ANCHOR', 'GENERIC_ANCHOR', 'SENTENCE_LIKE', 'URL_LIKE', 'BRAND_ONLY', 'NAVIGATIONAL'];

    /** Folded phrases that only look for the business itself (contact, address, login…), not for content. */
    private const NAVIGATIONAL = [
        'lien he', 'dia chi', 'hotline', 'so dien thoai', 'sdt', 'zalo', 'facebook', 'fanpage', 'website', 'trang chu',
        'dang nhap', 'dang ky', 'gio hang', 'thanh toan', 'tuyen dung', 'gioi thieu', 'chinh sach', 'bang gia lien he',
    ];

    /** Folded words every production page carries: a run made only of these never ties a phrase to one direction. */
    private const GENERIC_WORDS = [
        'dat', 'may', 'xuong', 'cong', 'ty', 'in', 'logo', 'san', 'xuat', 'gia', 'bao', 'bang', 're', 'theo', 'yeu', 'cau', 'cho',
        'va', 'cac', 'loai', 'mau', 'balo', 'ba', 'lo', 'tui', 'xach', 'cap', 'dich', 'vu', 'tai', 'tphcm', 'hcm', 'tp', 'doanh',
        'nghiep', 'nhu', 'san', 'pham', 'dong', 'quy', 'trinh', 'chuan', 'toi', 'uu', 'chat', 'luong', 'cao', 'hop', 'phat', 'uy', 'tin',
    ];

    /** Folded words that do not make two phrases different searches. */
    private const FILLER_WORDS = ['cac', 'loai', 'mau', 'dong', 'tai', 'tphcm', 'hcm', 'tp', 'ho', 'chi', 'minh', 'cho', 'va', 'cua', 'mot', 'chiec', 'hop', 'phat', 'uy', 'tin', 'chuyen', 'nghiep'];

    /** Score a topic loses for every article it already has, so one topic cannot take the whole month. */
    private const TOPIC_REPEAT_COST = 4.0;

    /** @var (callable(int, string): list<array<string, mixed>>)|null test seam: replaces the paged inventory read */
    private $inventory = null;

    public function __construct(
        private readonly ?FoundationCaseStudyDetector $caseStudy = null,
    ) {}

    /** @param callable(int, string): list<array<string, mixed>> $inventory */
    public function withInventory(callable $inventory): self
    {
        $clone = clone $this;
        $clone->inventory = $inventory;

        return $clone;
    }

    /**
     * @return array{
     *     version: string, site_id: int, kind: string, scanned: int, truncated: bool, eligible: int,
     *     excluded: array<string, int>, excluded_samples: list<array<string, mixed>>,
     *     signals: array<string, mixed>, items: list<array<string, mixed>>
     * }
     */
    public function pool(int $siteId, string $kind, ?string $domain = null): array
    {
        $kind = $kind === 'rewrite' ? 'rewrite' : 'new';
        [$raw, $truncated] = $this->scan($siteId, $kind);
        $ids = array_values(array_filter(array_map(static fn (array $r): int => (int) ($r['object_id'] ?? 0), $raw)));
        $context = [
            'strategy' => $this->strategy($siteId),
            'brand' => $this->brandTokens($domain),
            'kf' => $this->assessments($siteId, $kind === 'new' ? 'keyword' : 'article', $ids),
            'cls' => $kind === 'new' ? $this->siteKeywordClass($siteId, $ids) : [],
            'topics' => $kind === 'new' ? app(PlanningWorkBreakdownService::class)->topicsForKeywords($siteId, $ids) : [],
            'gsc' => $kind === 'new' ? $this->gscQueries($siteId) : [],
        ];

        return $this->rank($siteId, $kind, $raw, $context) + ['truncated' => $truncated];
    }

    /**
     * Pure ranking and filtering of already-read candidates (no database).
     *
     * @param  list<array<string, mixed>>  $raw
     * @param  array{strategy?: array<string, mixed>, brand?: list<string>, kf?: array<int, array<string, mixed>>, cls?: array<int, array<string, mixed>>, topics?: array<int, string>, gsc?: array<string, array<string, mixed>>}  $context
     * @return array<string, mixed>
     */
    public function rank(int $siteId, string $kind, array $raw, array $context): array
    {
        $kind = $kind === 'rewrite' ? 'rewrite' : 'new';
        $strategy = ($context['strategy'] ?? null) ?: ['version' => null, 'directions' => [], 'core_topics' => []];
        $brand = $context['brand'] ?? [];
        $kf = $context['kf'] ?? [];
        $cls = $context['cls'] ?? [];
        $topics = $context['topics'] ?? [];
        $gsc = $context['gsc'] ?? [];
        $out = [];
        $excluded = [];
        $samples = [];

        $detector = $this->caseStudy ?? app(FoundationCaseStudyDetector::class);
        if ($kind === 'new') {
            foreach ($raw as $r) {
                $id = (int) $r['object_id'];
                $phrase = trim((string) ($r['phrase'] ?? ''));
                $reason = $this->newExclusion($phrase, $kf[$id] ?? [], $cls[$id] ?? [], $brand)
                    ?? $this->customerPage($phrase, $kf[$id] ?? [], $detector);
                if ($reason !== null) {
                    $excluded[$reason['code']] = ($excluded[$reason['code']] ?? 0) + 1;
                    if (count($samples) < 40) {
                        $samples[] = ['ref' => 'keyword:'.$id, 'phrase' => $phrase, 'reason' => $reason['code'], 'evidence' => $reason['evidence']];
                    }

                    continue;
                }
                $signals = $this->newSignals($phrase, $r, $kf[$id] ?? [], $cls[$id] ?? [], $gsc, $strategy, $topics[$id] ?? null);
                $out[] = $r + ['score' => $signals['score'], 'signals' => $signals, 'topic' => $topics[$id] ?? null];
            }
        } else {
            foreach ($raw as $r) {
                $id = (int) $r['object_id'];
                $title = trim((string) ($r['title'] ?? ''));
                $reason = $this->rewriteExclusion($r, $kf[$id] ?? [], $detector);
                if ($reason !== null) {
                    $excluded[$reason['code']] = ($excluded[$reason['code']] ?? 0) + 1;
                    if (count($samples) < 40) {
                        $samples[] = ['ref' => 'article:'.$id, 'title' => $title, 'reason' => $reason['code'], 'evidence' => $reason['evidence']];
                    }

                    continue;
                }
                $signals = $this->rewriteSignals($r, $kf[$id] ?? [], $strategy);
                $out[] = $r + ['score' => $signals['score'], 'signals' => $signals];
            }
        }

        usort($out, static function (array $a, array $b): int {
            return [$b['score'], (int) ($b['search_volume'] ?? -1), $a['object_id']] <=> [$a['score'], (int) ($a['search_volume'] ?? -1), $b['object_id']];
        });
        ksort($excluded);
        $out = $this->spread($out);

        return [
            'version' => self::VERSION,
            'site_id' => $siteId,
            'kind' => $kind,
            'scanned' => count($raw),
            'truncated' => false,
            'eligible' => count($out),
            'excluded' => $excluded,
            'excluded_samples' => $samples,
            'signals' => [
                'master_strategy_version' => $strategy['version'],
                'master_strategy_directions' => count($strategy['directions']),
                'with_kf_relevance' => count(array_filter($out, static fn (array $i): bool => ($i['signals']['kf_relevance'] ?? null) !== null)),
                'with_strategy_match' => count(array_filter($out, static fn (array $i): bool => ($i['signals']['strategy_match'] ?? null) !== null)),
                'with_gsc' => count(array_filter($out, static fn (array $i): bool => ($i['signals']['gsc_impressions'] ?? 0) > 0)),
                'with_search_volume' => count(array_filter($out, static fn (array $i): bool => ($i['search_volume'] ?? null) !== null)),
                'with_seo_score' => count(array_filter($out, static fn (array $i): bool => ($i['seo_score'] ?? null) !== null)),
            ],
            'items' => $out,
        ];
    }

    /** @return array{0: list<array<string, mixed>>, 1: bool} */
    private function scan(int $siteId, string $kind): array
    {
        if ($this->inventory !== null) {
            $rows = array_values(($this->inventory)($siteId, $kind));

            return [array_slice($rows, 0, self::MAX_SCAN), count($rows) > self::MAX_SCAN];
        }
        $service = app(ContentPlanCandidateService::class);
        $rows = [];
        $after = 0;
        try {
            while (count($rows) < self::MAX_SCAN) {
                $page = $kind === 'rewrite'
                    ? $service->rewriteCandidatePage($siteId, null, SeoContentPlan::SCOPE_OUTSIDE, $after, self::PAGE)
                    : $service->newCandidatePage($siteId, null, $after, self::PAGE);
                foreach ($page['items'] as $item) {
                    $rows[] = $item;
                }
                if ($page['next_after'] === null) {
                    return [$rows, false];
                }
                $after = (int) $page['next_after'];
            }
        } catch (\Throwable $e) {
            Log::warning('planning.candidate_pool.scan_failed', ['site_id' => $siteId, 'kind' => $kind, 'error' => $e->getMessage()]);
        }

        return [$rows, count($rows) >= self::MAX_SCAN];
    }

    /**
     * @param  array<string, mixed>  $kf
     * @param  array<string, mixed>  $cls
     * @param  list<string>  $brand
     * @return array{code: string, evidence: string}|null
     */
    private function newExclusion(string $phrase, array $kf, array $cls, array $brand): ?array
    {
        $folded = self::fold($phrase);
        if ($folded === '' || count(explode(' ', $folded)) < 2) {
            return ['code' => 'junk_too_short', 'evidence' => 'Cụm từ dưới 2 từ'];
        }
        if (preg_match('/^[\d\s\W]+$/u', $phrase) === 1) {
            return ['code' => 'junk_no_words', 'evidence' => 'Chỉ có số hoặc ký hiệu'];
        }
        $relevance = is_string($kf['relevance'] ?? null) ? $kf['relevance'] : null;
        if ($relevance !== null && in_array($relevance, self::EXCLUDE_RELEVANCE, true)) {
            return ['code' => $relevance === 'junk' ? 'kf_junk' : 'kf_off_strategy', 'evidence' => 'Keyword Foundation: relevance = '.$relevance];
        }
        if (($kf['decision'] ?? null) === 'quarantine') {
            return ['code' => 'kf_quarantine', 'evidence' => 'Keyword Foundation: decision = quarantine'];
        }
        $zone = is_array($kf['skill_mapping'] ?? null) ? ($kf['skill_mapping']['industry_zone'] ?? null) : null;
        if (is_string($zone) && in_array($zone, self::EXCLUDE_ZONES, true)) {
            return ['code' => 'off_direction', 'evidence' => 'Keyword Skill Mapping: industry_zone = '.$zone];
        }
        foreach ((array) ($kf['quality_tags'] ?? []) as $tag) {
            if (is_string($tag) && in_array(strtoupper($tag), self::EXCLUDE_QUALITY, true)) {
                return ['code' => 'quality_'.strtolower($tag), 'evidence' => 'Quality Tag đã duyệt: '.$tag];
            }
        }
        if (($cls['seo_intent'] ?? null) === 'navigational') {
            return ['code' => 'navigational', 'evidence' => 'Phân loại ý định: navigational'];
        }
        if (in_array($cls['phrase_kind'] ?? null, self::EXCLUDE_PHRASE_KINDS, true)) {
            return ['code' => 'junk_'.$cls['phrase_kind'], 'evidence' => 'Phân loại cụm từ: '.$cls['phrase_kind']];
        }
        foreach (self::NAVIGATIONAL as $nav) {
            if (preg_match('/(^| )'.preg_quote($nav, '/').'( |$)/', $folded) === 1) {
                return ['code' => 'navigational', 'evidence' => 'Cụm điều hướng: "'.$nav.'"'];
            }
        }
        if ($brand !== [] && $this->isBrandQuery($folded, $brand)) {
            return ['code' => 'navigational_brand', 'evidence' => 'Tìm tên thương hiệu của website'];
        }

        return null;
    }

    /**
     * A page about one customer's product is a Case Study, not a topic to write about (same rule as rewrites). The
     * detector is over-inclusive by design, so only its high-confidence hits count here.
     *
     * @param  array<string, mixed>  $kf
     * @return array{code: string, evidence: string}|null
     */
    private function customerPage(string $phrase, array $kf, FoundationCaseStudyDetector $detector): ?array
    {
        foreach ((array) ($kf['system_tags'] ?? []) as $tag) {
            if (is_string($tag) && in_array(strtoupper($tag), ['CASE_STUDY', 'OUTDATED'], true)) {
                return ['code' => strtolower($tag), 'evidence' => 'Keyword Foundation system tag: '.$tag];
            }
        }
        $hit = $detector->detect($phrase);

        return $hit !== null && ($hit['confidence'] ?? null) === 'high'
            ? ['code' => 'case_study', 'evidence' => (string) ($hit['reason'] ?? 'case study')]
            : null;
    }

    /**
     * Ranked rows → the order they are taken in: the best row of the topic that is worth most after what the topic
     * already received. Rows that repeat a phrase already taken (same words, other order or filler) come last.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function spread(array $rows): array
    {
        $queues = [];
        $seen = [];
        $repeats = [];
        foreach ($rows as $i => $row) {
            $text = (string) ($row['phrase'] ?? $row['title'] ?? '');
            $words = array_values(array_unique(array_diff(explode(' ', self::fold($text)), self::FILLER_WORDS)));
            sort($words);
            $sense = implode(' ', $words);
            if (isset($seen[$sense])) {
                $repeats[] = $row;

                continue;
            }
            $seen[$sense] = true;
            $topic = self::fold((string) ($row['topic'] ?? ''));
            $queues[$topic === '' ? '#'.$i : $topic][] = $row;
        }
        $heap = new \SplPriorityQueue;
        $order = PHP_INT_MAX;
        foreach ($queues as $topic => $queue) {
            $heap->insert([(string) $topic, 0], [(float) $queue[0]['score'], $order--]);
        }
        $out = [];
        while (! $heap->isEmpty()) {
            [$topic, $n] = $heap->extract();
            $out[] = $queues[$topic][$n];
            if (isset($queues[$topic][++$n])) {
                $heap->insert([$topic, $n], [(float) $queues[$topic][$n]['score'] - self::TOPIC_REPEAT_COST * $n, $order--]);
            }
        }

        return array_merge($out, $repeats);
    }

    /**
     * @param  array<string, mixed>  $r
     * @param  array<string, mixed>  $kf
     * @return array{code: string, evidence: string}|null
     */
    private function rewriteExclusion(array $r, array $kf, FoundationCaseStudyDetector $detector): ?array
    {
        foreach ((array) ($kf['system_tags'] ?? []) as $tag) {
            if (is_string($tag) && in_array(strtoupper($tag), ['CASE_STUDY', 'OUTDATED'], true)) {
                return ['code' => strtolower($tag), 'evidence' => 'Keyword Foundation system tag: '.$tag];
            }
        }
        $hit = $detector->detect((string) ($r['focus_keyword'] ?? ''), [
            'wp_post_type' => $r['wp_post_type'] ?? null,
            'title' => (string) ($r['title'] ?? ''),
            'seo_focus_keyword' => (string) ($r['focus_keyword'] ?? ''),
        ]);
        if ($hit !== null) {
            return ['code' => 'case_study', 'evidence' => (string) ($hit['reason'] ?? 'case study')];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $r
     * @param  array<string, mixed>  $kf
     * @param  array<string, mixed>  $cls
     * @param  array<string, array{impressions: int, clicks: int, position: ?float}>  $gsc
     * @param  array<string, mixed>  $strategy
     * @return array<string, mixed>
     */
    private function newSignals(string $phrase, array $r, array $kf, array $cls, array $gsc, array $strategy, ?string $topic): array
    {
        $score = 0.0;
        $why = [];
        $relevance = is_string($kf['relevance'] ?? null) ? $kf['relevance'] : null;
        if ($relevance !== null && isset(self::RELEVANCE_SCORE[$relevance])) {
            $score += self::RELEVANCE_SCORE[$relevance];
            $why[] = 'KF '.$relevance;
        }
        $dirIds = array_values(array_filter((array) ($kf['strategy_directions'] ?? []), 'is_string'));
        $match = null;
        foreach ($dirIds as $id) {
            if (isset($strategy['directions'][$id])) {
                $match = ['direction_id' => $id, 'name' => $strategy['directions'][$id]['name'], 'audience' => $strategy['directions'][$id]['audience'], 'by' => 'keyword_foundation'];
                break;
            }
        }
        $folded = self::fold($phrase);
        if ($match === null) {
            $match = $this->hintMatch($folded, $strategy);
        }
        if ($match !== null) {
            $score += $match['by'] === 'keyword_foundation' ? 25 : 15;
            $why[] = 'Master Strategy: '.$match['name'];
        } elseif ($this->coreTopicMatch($folded, $strategy)) {
            $score += 10;
            $why[] = 'Master Strategy: chủ đề lõi';
        }
        $g = $gsc[$folded] ?? null;
        if ($g !== null && $g['impressions'] > 0) {
            $score += min(25.0, 5.0 * log10(1 + $g['impressions']));
            if ($g['position'] !== null && $g['position'] > 10 && $g['position'] <= 40) {
                $score += 5;
                $why[] = 'GSC: hiển thị nhưng vị trí '.round($g['position'], 1);
            } else {
                $why[] = 'GSC: '.$g['impressions'].' lượt hiển thị';
            }
        }
        $volume = is_numeric($r['search_volume'] ?? null) ? (int) $r['search_volume'] : null;
        if ($volume !== null && $volume > 0) {
            $score += min(15.0, 3.75 * log10(1 + $volume));
            $why[] = 'Volume '.$volume;
        }
        if (in_array($cls['seo_intent'] ?? null, ['commercial', 'transactional'], true)) {
            $score += 4;
        }
        if ($topic !== null) {
            $score += 3;
        }

        return [
            'score' => round($score, 2),
            'kf_relevance' => $relevance,
            'kf_directions' => $dirIds,
            'strategy_match' => $match,
            'gsc_impressions' => $g['impressions'] ?? 0,
            'gsc_clicks' => $g['clicks'] ?? 0,
            'gsc_position' => $g['position'] ?? null,
            'seo_intent' => $cls['seo_intent'] ?? null,
            'search_volume' => $volume,
            'why' => $why === [] ? ['Chưa có tín hiệu KF / Master Strategy / GSC: xếp cuối'] : $why,
        ];
    }

    /**
     * @param  array<string, mixed>  $r
     * @param  array<string, mixed>  $kf
     * @param  array<string, mixed>  $strategy
     * @return array<string, mixed>
     */
    private function rewriteSignals(array $r, array $kf, array $strategy): array
    {
        $score = 0.0;
        $why = [];
        $seo = is_numeric($r['seo_score'] ?? null) ? (float) $r['seo_score'] : null;
        if ($seo !== null) {
            $score += max(0.0, 100.0 - $seo) * 0.4;
            $why[] = 'SEO Score '.round($seo);
        }
        $folded = self::fold(trim(($r['focus_keyword'] ?? '').' '.($r['title'] ?? '')));
        $match = $this->hintMatch($folded, $strategy);
        if ($match !== null) {
            $score += 15;
            $why[] = 'Master Strategy: '.$match['name'];
        } elseif ($this->coreTopicMatch($folded, $strategy)) {
            $score += 8;
            $why[] = 'Master Strategy: chủ đề lõi';
        }
        $updated = strtotime((string) ($r['updated_at'] ?? '')) ?: null;
        if ($updated !== null) {
            $months = max(0, (int) floor((time() - $updated) / (30 * 86400)));
            $score += min(15, $months);
            if ($months >= 12) {
                $why[] = $months.' tháng chưa cập nhật';
            }
        }
        if (($r['focus_keyword'] ?? null) === null || $r['focus_keyword'] === '') {
            $why[] = 'Chưa có từ khóa chính';
        }

        return [
            'score' => round($score, 2),
            'seo_score' => $seo,
            'strategy_match' => $match,
            'why' => $why === [] ? ['Chưa có SEO Score / Master Strategy: xếp theo thời gian cập nhật'] : $why,
        ];
    }

    /** @return array<string, mixed>|null */
    private function hintMatch(string $folded, array $strategy): ?array
    {
        if ($folded === '') {
            return null;
        }
        $tokens = array_flip(explode(' ', $folded));
        foreach ($strategy['directions'] as $id => $dir) {
            foreach ($dir['hints'] as $hint) {
                $ht = explode(' ', $hint);
                if (count($ht) >= 2 && count(array_diff($ht, array_keys($tokens))) === 0) {
                    return ['direction_id' => $id, 'name' => $dir['name'], 'audience' => $dir['audience'], 'by' => 'keywords_hint', 'hint' => $hint];
                }
            }
        }

        return $this->nameMatch($folded, $strategy);
    }

    /**
     * Directions approved without keywords_hint: two or more consecutive words shared with the direction's name, at
     * least one of them specific ("vải canvas", not "may balo"). The longest shared run wins.
     *
     * @return array<string, mixed>|null
     */
    private function nameMatch(string $folded, array $strategy): ?array
    {
        $words = explode(' ', $folded);
        $n = count($words);
        $best = null;
        foreach ($strategy['directions'] as $id => $dir) {
            if ($dir['hints'] !== []) {
                continue;
            }
            $name = ' '.self::fold($dir['name']).' ';
            for ($len = $n; $len >= 2 && $len > ($best['len'] ?? 1); $len--) {
                for ($i = 0; $i + $len <= $n; $i++) {
                    $run = array_slice($words, $i, $len);
                    if (array_diff($run, self::GENERIC_WORDS) !== [] && str_contains($name, ' '.implode(' ', $run).' ')) {
                        $best = ['len' => $len, 'match' => ['direction_id' => $id, 'name' => $dir['name'], 'audience' => $dir['audience'], 'by' => 'direction_name', 'hint' => implode(' ', $run)]];
                        break 2;
                    }
                }
            }
        }

        return $best['match'] ?? null;
    }

    private function coreTopicMatch(string $folded, array $strategy): bool
    {
        foreach ($strategy['core_topics'] as $topic) {
            if ($topic !== '' && str_contains(' '.$folded.' ', ' '.$topic.' ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalise an active Master Strategy (MasterStrategyService::active shape) for ranking.
     *
     * @param  array<string, mixed>|null  $active
     * @return array<string, mixed>
     */
    public function strategyFrom(?array $active): array
    {
        $out = ['version' => null, 'directions' => [], 'core_topics' => []];
        if (! is_array($active)) {
            return $out;
        }
        $out['version'] = isset($active['version']) ? (int) $active['version'] : null;
        $body = (array) ($active['body'] ?? []);
        foreach ((array) ($body['directions'] ?? []) as $dir) {
            if (! is_array($dir) || ($dir['status'] ?? 'active') !== 'active' || ! is_string($dir['id'] ?? null)) {
                continue;
            }
            $hints = [];
            foreach ((array) ($dir['keywords_hint'] ?? []) as $h) {
                $f = self::fold((string) $h);
                if ($f !== '') {
                    $hints[] = $f;
                }
            }
            $audience = trim((string) ($dir['audience'] ?? ''));
            $out['directions'][$dir['id']] = ['name' => (string) ($dir['name'] ?? $dir['id']), 'audience' => $audience !== '' ? mb_substr($audience, 0, 200) : null, 'hints' => array_values(array_unique($hints))];
        }
        foreach ((array) ($body['core_topics'] ?? []) as $t) {
            $f = self::fold((string) $t);
            if (count(explode(' ', $f)) >= 2) {
                $out['core_topics'][] = $f;
            }
        }

        return $out;
    }

    /** @return array{version: ?int, directions: array<string, array{name: string, audience: ?string, hints: list<string>}>, core_topics: list<string>} */
    private function strategy(int $siteId): array
    {
        try {
            $active = app(MasterStrategyService::class)->active($siteId);
        } catch (\Throwable) {
            $active = null;
        }

        return $this->strategyFrom(is_array($active) ? $active : null);
    }

    /**
     * Current Keyword Foundation assessments (approved values only; superseded rows ignored).
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function assessments(int $siteId, string $type, array $ids): array
    {
        if ($ids === [] || ! Schema::connection('omi_seo_ai')->hasTable('seo_object_assessments')) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $rows = DB::connection('omi_seo_ai')->table('seo_object_assessments')
                ->where('site_id', $siteId)->where('object_type', $type)->whereIn('object_id', $chunk)->whereNull('superseded_at')
                ->whereIn('field', ['relevance', 'decision', 'strategy_directions', 'skill_mapping', 'quality_tags', 'system_tags'])
                ->get(['object_id', 'field', 'value']);
            foreach ($rows as $row) {
                $out[(int) $row->object_id][(string) $row->field] = json_decode((string) $row->value, true);
            }
        }

        return $out;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array{phrase_kind: ?string, seo_intent: ?string}>
     */
    private function siteKeywordClass(int $siteId, array $ids): array
    {
        if ($ids === [] || ! Schema::connection('omi_seo_ai')->hasTable('seo_site_keywords')) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::connection('omi_seo_ai')->table('seo_site_keywords')->where('site_id', $siteId)->whereIn('keyword_id', $chunk)
                ->get(['keyword_id', 'phrase_kind', 'seo_intent']) as $row) {
                $out[(int) $row->keyword_id] = ['phrase_kind' => $row->phrase_kind, 'seo_intent' => $row->seo_intent];
            }
        }

        return $out;
    }

    /**
     * Site-level GSC queries of the last 90 days, folded; the top 5000 by impressions.
     *
     * @return array<string, array{impressions: int, clicks: int, position: ?float}>
     */
    private function gscQueries(int $siteId): array
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_gsc_daily_metrics')) {
            return [];
        }
        try {
            $rows = DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')
                ->where('site_id', $siteId)
                ->where('metric_date', '>=', now()->subDays(self::GSC_DAYS)->toDateString())
                ->whereNotNull('query')->where('query', '!=', '')
                ->where(static function ($q): void {
                    $q->whereNull('page')->orWhere('page', '');
                })
                ->groupBy('query')
                ->selectRaw('query, SUM(impressions) as impressions, SUM(clicks) as clicks, SUM(position * impressions) as pos_weight')
                ->orderByDesc('impressions')->limit(5000)->get();
        } catch (\Throwable $e) {
            Log::warning('planning.candidate_pool.gsc_failed', ['site_id' => $siteId, 'error' => $e->getMessage()]);

            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $key = self::fold((string) $row->query);
            $imp = (int) $row->impressions;
            $prev = $out[$key] ?? ['impressions' => 0, 'clicks' => 0, 'pos_weight' => 0.0];
            $out[$key] = [
                'impressions' => $prev['impressions'] + $imp,
                'clicks' => $prev['clicks'] + (int) $row->clicks,
                'pos_weight' => $prev['pos_weight'] + (float) $row->pos_weight,
            ];
        }
        foreach ($out as $k => $v) {
            $out[$k] = ['impressions' => $v['impressions'], 'clicks' => $v['clicks'], 'position' => $v['impressions'] > 0 ? round($v['pos_weight'] / $v['impressions'], 1) : null];
        }

        return $out;
    }

    /** @return list<string> distinctive brand tokens from the domain (e.g. mayhopphat → may hop phat) */
    public function brandTokens(?string $domain): array
    {
        $domain = strtolower(trim((string) $domain));
        if ($domain === '') {
            return [];
        }
        $label = preg_replace('/^www\./', '', $domain);
        $label = (string) explode('.', (string) $label)[0];

        return $label === '' ? [] : [$label];
    }

    /** A query that only names the site's own brand. */
    private function isBrandQuery(string $folded, array $brand): bool
    {
        // Only the exact brand ("may hop phat", "cong ty may hop phat"); a domain that is itself a generic phrase
        // (congtybalo → "cong ty balo") is a real search, not navigation.
        $compact = str_replace(' ', '', $folded);
        foreach ($brand as $label) {
            if (strlen($label) < 6 || str_starts_with($label, 'congty')) {
                continue;
            }
            if (in_array($compact, [$label, 'congty'.$label, 'xuong'.$label], true)) {
                return true;
            }
        }

        return false;
    }

    public static function fold(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = str_replace(['đ', 'Đ'], 'd', $text);
        $text = Str::ascii($text);
        $text = (string) preg_replace('/[^a-z0-9]+/', ' ', $text);

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }
}
