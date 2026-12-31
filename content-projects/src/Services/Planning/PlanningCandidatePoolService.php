<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanCandidateService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationCaseStudyDetector;
use Omnichannel\Addons\ContentProjects\Services\Foundation\MasterStrategyService;
use Omnichannel\Addons\ContentProjects\Services\Keywords\KeywordPlanReasons;
use Omnichannel\Addons\ContentProjects\Services\Keywords\KeywordStrategyReader;
use Omnichannel\Addons\ContentProjects\Services\Keywords\KeywordTopicLinker;
use Omnichannel\Addons\WordPress\Services\SitePrimaryLanguageService;

/**
 * Planning candidate pool of one website: the FULL eligible range (keyset pages, not the first 30), ranked by
 * Keyword Foundation, Master Strategy and GSC, with navigational, junk, off-direction and case-study objects
 * removed WITH their reason. Paid search volume is a bonus signal, never required.
 *
 * Read only: no reservation, no plan item, no assessment write.
 */
final class PlanningCandidatePoolService
{
    public const VERSION = 'planning-candidate-pool.v2';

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
    public const GENERIC_WORDS = [
        'dat', 'may', 'xuong', 'cong', 'ty', 'in', 'logo', 'san', 'xuat', 'gia', 'bao', 'bang', 're', 'theo', 'yeu', 'cau', 'cho',
        'va', 'cac', 'loai', 'mau', 'balo', 'ba', 'lo', 'tui', 'xach', 'cap', 'dich', 'vu', 'tai', 'tphcm', 'hcm', 'tp', 'doanh',
        'nghiep', 'nhu', 'san', 'pham', 'dong', 'quy', 'trinh', 'chuan', 'toi', 'uu', 'chat', 'luong', 'cao', 'hop', 'phat', 'uy', 'tin',
        'thoi', 'trang', 'ca', 'nhan', 'thuong', 'hieu', 'chu', 'de',
    ];

    /** Folded words that name something these websites make or explain. A phrase without any is too general to plan. */
    private const SUBJECT = '/ (balo|tui|cap|vali|vi|bop|vai|canvas|pp|pvc|eva|khoa keo|day khoa|sua khoa|soi|logo|theu|dem|mut|leu|nylon|oxford|polyester|cotton|kate|tote|bao bi|qua tang|khau trang|day keo|day rut|day deo) /';

    /** Folded shape of a Vietnamese syllable; anything else is a foreign word: a technical term or somebody's name. */
    private const SYLLABLE = '/^(ngh|ng|nh|gh|gi|kh|ph|qu|th|tr|ch|[bcdghklmnpqrstvx])?[aeiouy]{1,3}(ch|ng|nh|[cmnpt])?$/';

    /** Folded product nouns: a phrase needs one, and something specific about it, to become a product page. */
    private const PRODUCT = '/ (balo|tui|cap|vali|vi|bop|bao|khau trang|hop but) /';

    /** Folded words of a question, advice or a workshop: the reader wants an article (or the service), not a design. */
    private const NOT_PRODUCT = '/ (la gi|nao|nen|top|review|so sanh|tai sao|vi sao|bao nhieu|the nao|nhu the nao|cach|huong dan|goi y|bao quan|sua|giat|ky thuat|quy trinh|meo|kinh nghiem|checklist|kiem tra|tieu chuan|bang gia|bao gia|bi quyet|xu huong|phan biet|cau tao|y nghia|dia chi|xuong|cong ty|co so|gia cong|san xuat|nha may|dich vu|thi truong|nguyen lieu|phu lieu|chat lieu|loai vai|vai'
        .'|kiem soat|size|kich thuoc|thong so|shop|cua hang|cac hang|hang balo|thuong hieu|noi tieng|loi ich|cong dung|uu diem|day keo|day deo|khoa|phu kien|yeu to|tieu chi|giai ma|giai phap|o dau|phoi|phat sinh|don vi|chon|mua|su dung|cac cong nghe|cac loai|uy tin|gia re'
        .'|phong chu|bai viet|may may|ca nhan hoa|lam ra|\d+ (mau|kieu)) /';

    /** Foreign words that are products, materials, techniques or formats, not customers. */
    private const FOREIGN_TERMS = [
        'balo', 'vali', 'laptop', 'logo', 'canvas', 'cotton', 'messenger', 'polypropylen', 'nilon', 'nilong', 'cataloge', 'catalog', 'vat', 'video', 'website', 'seo', 'polyester', 'oxford', 'nylon', 'cordura', 'polypropylene', 'polyamide', 'polymer', 'poly', 'spandex', 'tote', 'local', 'brand',
        'marketing', 'size', 'inch', 'boutique', 'monogram', 'camping', 'rolltop', 'hardshell', 'briefcase', 'workshop', 'sale', 'vintage', 'mini', 'pattern', 'handmade',
        'online', 'non', 'woven', 'silicone', 'silicon', 'rpet', 'reach', 'rohs', 'gsm', 'eco', 'friendly', 'bio', 'based', 'leather', 'simili', 'neoprene', 'felt', 'kraft',
        'kaki', 'jean', 'jeans', 'denim', 'teambuilding', 'team', 'building', 'event', 'agency', 'spunbond', 'flexo', 'offset', 'decal', 'organic', 'catalogue', 'style',
        'unisex', 'basic', 'sport', 'gym', 'yoga', 'picnic', 'trekking', 'smartphone', 'tablet', 'camera', 'gaming', 'shop', 'checklist', 'oem', 'odm', 'tpu', 'pvc', 'eva',
        'kate', 'tyvek', 'ripstop', 'taslan', 'micro', 'mesh', 'airmesh', 'melange', 'polartherm', 'carabiner', 'zipper', 'inox', 'combo', 'quiet', 'luxury', 'poster', 'trend',
        'streetwear', 'minimalist', 'maximalism', 'recycled', 'smart', 'roll',
        'tphcm', 'hcm', 'usb', 'esg', 'fob', 'cmt', 'moq', 'aql', 'iso', 'gsm', 'b2b', 'o2o', 'edc', 'dtf', 'dtg', 'led', 'body', 'crossbody', 'clutch', 'monotone', 'trolley',
    ];

    /** Customers whose product pages carry no hint a rule could read (folded). Never a topic to write about. */
    private const CUSTOMER_NAMES = [
        'salonpas', 'khanh an', 'ngoc tien', 'con cung', 'orange shop', 'icaew', 'con meo', 'mead johnson', 'bobby', 'lumitel', 'dream mark', 'chuot con', 'tri duc',
    ];

    /** Below this, a row outside the approved Master Strategy is only taken when the matching ones run out. */
    private const OUTSIDE_STRATEGY_COST = 60.0;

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
        return array_diff_key($this->read($siteId, $kind === 'rewrite' ? 'rewrite' : 'new', $domain), ['dropped' => 0, 'facts' => 0]);
    }

    /**
     * The pool for new articles with every keyword it left out and why (`dropped`) and what is known about each (`facts`):
     * the keyword store shows these, so it cannot count differently from Planning.
     *
     * @return array<string, mixed>
     */
    public function classify(int $siteId, ?string $domain = null): array
    {
        return $this->read($siteId, 'new', $domain);
    }

    /** @return array<string, mixed> */
    private function read(int $siteId, string $kind, ?string $domain): array
    {
        [$raw, $truncated, $readFailed] = $this->scan($siteId, $kind);
        $ids = array_values(array_filter(array_map(static fn (array $r): int => (int) ($r['object_id'] ?? 0), $raw)));
        // What the survey and the strategy in effect say about each keyword: the same reading the keyword store shows.
        $facts = $kind === 'new' ? app(KeywordStrategyReader::class)->read($siteId, array_column($raw, 'phrase', 'object_id')) : null;
        $context = [
            'facts' => $facts,
            'held' => $facts === null ? [] : app(KeywordPlanReasons::class)->holding($siteId, $facts),
            'strategy' => $this->strategy($siteId),
            'brand' => $this->brandTokens($domain),
            'kf' => $this->assessments($siteId, $kind === 'new' ? 'keyword' : 'article', $ids),
            'cls' => $kind === 'new' ? $this->siteKeywordClass($siteId, $ids) : [],
            'topics' => $kind === 'new' ? app(PlanningWorkBreakdownService::class)->topicsForKeywords($siteId, $ids) : [],
            'gsc' => $kind === 'new' ? $this->gscQueries($siteId) : [],
            'language' => $kind === 'rewrite' && $this->inventory === null ? $this->primaryLanguage($siteId) : null,
            'pages' => $kind === 'new' && $this->inventory === null ? $this->existingPages($siteId) : null,
        ];

        // read_failed: a page of the inventory could not be read, so the numbers are not the whole inventory.
        return ['truncated' => $truncated] + $this->rank($siteId, $kind, $raw, $context) + ['read_failed' => $readFailed, 'facts' => $facts ?? []];
    }

    /**
     * Pure ranking and filtering of already-read candidates (no database).
     *
     * @param  list<array<string, mixed>>  $raw
     * @param  array{facts?: ?array<int, array<string, mixed>>, held?: array<int, array{code: string, evidence: string}>, strategy?: array<string, mixed>, brand?: list<string>, kf?: array<int, array<string, mixed>>, cls?: array<int, array<string, mixed>>, topics?: array<int, string>, gsc?: array<string, array<string, mixed>>, pages?: ?PlanningExistingPageMatcher}  $context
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
        $pages = $context['pages'] ?? null;
        $out = [];
        $excluded = [];
        $samples = [];
        $dropped = [];

        $detector = $this->caseStudy ?? app(FoundationCaseStudyDetector::class);
        if ($kind === 'new') {
            $linker = new KeywordTopicLinker($strategy['topics'] ?? [], $strategy['core_topics']);
            foreach ($raw as $r) {
                $id = (int) $r['object_id'];
                $phrase = trim((string) ($r['phrase'] ?? ''));
                $fact = $context['facts'][$id] ?? self::factFrom($phrase, $kf[$id] ?? [], $linker, $strategy);
                $kfRow = ['relevance' => $fact['relevance']] + ($kf[$id] ?? []);
                $reason = $this->newExclusion($phrase, $kfRow, $cls[$id] ?? [], $brand, $fact['state'])
                    ?? $this->customerPage($phrase, $kfRow, $detector) ?? $context['held'][$id] ?? null;
                $page = $reason === null ? $pages?->match($phrase) : null;
                if ($page !== null && $page['level'] === PlanningExistingPageMatcher::BLOCK) {
                    $reason = ['code' => $page['code'] === 'product_page' ? 'product_page' : 'existing_article', 'evidence' => 'Website đã có bài #'.$page['article_id'].' "'.$page['title'].'" ('.$page['reason'].')', 'article' => ['id' => (int) $page['article_id'], 'title' => (string) $page['title']]];
                }
                if ($reason !== null) {
                    $excluded[$reason['code']] = ($excluded[$reason['code']] ?? 0) + 1;
                    $dropped[$id] = $reason;
                    if (count($samples) < 40) {
                        $samples[] = ['ref' => 'keyword:'.$id, 'phrase' => $phrase, 'reason' => $reason['code'], 'evidence' => $reason['evidence']];
                    }

                    continue;
                }
                $signals = $this->newSignals($phrase, $r, $fact, $cls[$id] ?? [], $gsc, $strategy, $topics[$id] ?? null);
                if ($page !== null) {
                    // Probably the same search: a person decides. It is taken only after everything without a doubt.
                    $signals['existing_page'] = $page;
                    array_unshift($signals['why'], 'Cần xem lại: gần với trang #'.$page['article_id'].' "'.$page['title'].'" ('.$page['reason'].')');
                }
                $out[] = $r + ['score' => $signals['score'], 'signals' => $signals, 'topic' => $topics[$id] ?? null, 'content_type' => self::productPhrase($phrase, $signals['seo_intent']) ? 'product' : 'article'];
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
                $out[] = $r + ['score' => $signals['score'], 'signals' => $signals, 'content_type' => ($r['wp_post_type'] ?? null) === 'product' ? 'product' : 'article'];
            }
        }

        usort($out, static function (array $a, array $b): int {
            return [$b['score'], (int) ($b['search_volume'] ?? -1), $a['object_id']] <=> [$a['score'], (int) ($a['search_volume'] ?? -1), $b['object_id']];
        });
        ksort($excluded);
        $out = $this->spread($out);
        if (($context['language'] ?? null) !== null) {
            // Pages in another language are translations: they are improved only when the primary language runs out.
            $foreign = static fn (array $r): bool => ($r['language'] ?? '') !== '' && $r['language'] !== $context['language'];
            $out = array_merge(
                array_values(array_filter($out, static fn (array $r): bool => ! $foreign($r))),
                array_map(static fn (array $r): array => ['last' => true] + $r, array_values(array_filter($out, $foreign))),
            );
        }

        return [
            'version' => self::VERSION,
            'site_id' => $siteId,
            'kind' => $kind,
            'scanned' => count($raw),
            'truncated' => false,
            'eligible' => count($out),
            'excluded' => $excluded,
            'excluded_samples' => $samples,
            'dropped' => $dropped,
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

    /** @return array{0: list<array<string, mixed>>, 1: bool, 2: bool} rows, more than can be scanned, a read failed */
    private function scan(int $siteId, string $kind): array
    {
        if ($this->inventory !== null) {
            $rows = array_values(($this->inventory)($siteId, $kind));

            return [array_slice($rows, 0, self::MAX_SCAN), count($rows) > self::MAX_SCAN, false];
        }
        $service = app(ContentPlanCandidateService::class);
        // New articles are written in the website's primary language; the other languages are its translations.
        $language = $kind === 'new' ? $this->primaryLanguage($siteId) : null;
        $rows = [];
        $after = 0;
        try {
            while (count($rows) < self::MAX_SCAN) {
                $page = $kind === 'rewrite'
                    ? $service->rewriteCandidatePage($siteId, null, SeoContentPlan::SCOPE_OUTSIDE, $after, self::PAGE)
                    : $service->newCandidatePage($siteId, $language, $after, self::PAGE);
                foreach ($page['items'] as $item) {
                    $rows[] = $item;
                }
                if ($page['next_after'] === null) {
                    return [$rows, false, false];
                }
                $after = (int) $page['next_after'];
            }
        } catch (\Throwable $e) {
            Log::warning('planning.candidate_pool.scan_failed', ['site_id' => $siteId, 'kind' => $kind, 'error' => $e->getMessage()]);

            return [$rows, false, true];
        }

        return [$rows, true, false];
    }

    /**
     * @param  array<string, mixed>  $kf
     * @param  array<string, mixed>  $cls
     * @param  list<string>  $brand
     * @return array{code: string, evidence: string}|null
     */
    private function newExclusion(string $phrase, array $kf, array $cls, array $brand, string $state): ?array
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
            // The strategy changed since: neither taken nor given up, the Agent has to look at it again first.
            return $state === KeywordStrategyReader::RECHECK ? ['code' => 'kf_recheck', 'evidence' => 'Agent từng xếp ngoài chiến lược, chiến lược đã đổi: chờ đánh giá lại']
                : ['code' => $relevance === 'junk' ? 'kf_junk' : 'kf_off_strategy', 'evidence' => 'Keyword Foundation: relevance = '.$relevance];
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

    /** Customer named in a title or phrase that the detector has no pattern for. */
    public static function customerIn(string $text): ?string
    {
        $folded = ' '.self::fold($text).' ';
        foreach (self::CUSTOMER_NAMES as $name) {
            if (str_contains($folded, ' '.$name.' ')) {
                return $name;
            }
        }

        return null;
    }

    /** A specific product somebody could order: it can become a new product page (a design we offer to make). */
    public static function productPhrase(string $phrase, ?string $intent = null): bool
    {
        $text = ' '.str_replace('ba lo', 'balo', self::fold($phrase)).' ';

        return $intent !== 'informational' && preg_match(self::PRODUCT, $text) === 1 && preg_match(self::NOT_PRODUCT, $text) !== 1
            && count(array_diff(explode(' ', trim($text)), self::GENERIC_WORDS)) >= 2;
    }

    /**
     * Ranked rows → the order they are taken in for `$count` items of which `$products` are product pages. A type that
     * runs short is filled with the other one, so the number of items never depends on the mix.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function byContentMix(array $rows, int $products, int $count): array
    {
        $want = ['product' => max(0, min($products, $count)), 'article' => max(0, $count - $products)];
        $first = [];
        $rest = ['article' => [], 'product' => []];
        foreach ($rows as $row) {
            $type = ($row['content_type'] ?? null) === 'product' ? 'product' : 'article';
            if ($want[$type] > 0 && ($row['last'] ?? false) !== true) {
                $want[$type]--;
                $first[] = $row;
            } else {
                // A keyword that could be a product is written as an article once the products are there.
                $rest[$type][] = ($row['object_type'] ?? 'keyword') === 'keyword' ? ['content_type' => 'article'] + $row : $row;
            }
        }

        return array_merge($first, $rest['article'], $rest['product']);
    }

    /**
     * Candidates per content type, with the demand behind them: what the Agent proposes the mix from.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, array{candidates: int, in_strategy: int, impressions: int}>
     */
    public static function typeEvidence(array $rows): array
    {
        $out = array_fill_keys(['article', 'product'], ['candidates' => 0, 'in_strategy' => 0, 'impressions' => 0]);
        foreach ($rows as $row) {
            if (($row['last'] ?? false) === true) {
                continue;
            }
            $type = ($row['content_type'] ?? null) === 'product' ? 'product' : 'article';
            $out[$type]['candidates']++;
            $out[$type]['in_strategy'] += ($row['signals']['in_strategy'] ?? ($row['signals']['strategy_match'] ?? null) !== null) ? 1 : 0;
            $out[$type]['impressions'] += (int) ($row['signals']['gsc_impressions'] ?? 0);
        }

        return $out;
    }

    /**
     * A phrase that names a real customer is not a topic for a new page: we would have to invent their order. The
     * detector is over-inclusive by design, so its low-confidence hits (retail brands, generic names) do not count.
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
        $name = self::customerIn($phrase);
        if ($name !== null) {
            return ['code' => 'case_study', 'evidence' => 'Trang sản phẩm của khách: "'.$name.'"'];
        }
        $hit = $detector->detect($phrase);

        return $hit !== null && in_array($hit['confidence'] ?? null, ['high', 'medium'], true)
            ? ['code' => 'case_study', 'evidence' => (string) ($hit['reason'] ?? 'case study')]
            : null;
    }

    /** The website's live and draft pages, for the duplicate check; null when they cannot be read. */
    private function existingPages(int $siteId): ?PlanningExistingPageMatcher
    {
        try {
            $db = DB::connection('omi_seo_ai');
            $meta = [];
            foreach ($db->table('article_meta as m')->join('articles as a', 'a.id', '=', 'm.article_id')
                ->where('a.site_id', $siteId)->whereNull('a.deleted_at')->whereIn('m.meta_key', ['wp_post_type', ...ContentPlanCandidateService::FOCUS_KEYS])
                ->get(['m.article_id', 'm.meta_key', 'm.meta_value']) as $row) {
                $meta[(int) $row->article_id][(string) $row->meta_key] = $row->meta_value;
            }

            return new PlanningExistingPageMatcher($db->table('articles')->where('site_id', $siteId)->whereNull('deleted_at')->orderBy('id')->get(['id', 'title', 'status'])
                ->map(static fn ($row): array => [
                    'id' => (int) $row->id, 'title' => (string) $row->title, 'status' => (string) $row->status,
                    'focus' => ContentPlanCandidateService::focusKeyword($meta[(int) $row->id] ?? []), 'type' => $meta[(int) $row->id]['wp_post_type'] ?? null,
                ])->all());
        } catch (\Throwable $e) {
            Log::warning('planning.candidate_pool.pages_failed', ['site_id' => $siteId, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** The website's primary content language; null (no filter) when it is not configured. */
    private function primaryLanguage(int $siteId): ?string
    {
        try {
            $site = Site::query()->find($siteId);

            return $site instanceof Site ? app(SitePrimaryLanguageService::class)->resolvePrimaryLanguage($site) : null;
        } catch (\Throwable $e) {
            Log::warning('planning.candidate_pool.language_failed', ['site_id' => $siteId, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * What a phrase searches for, without word order, praise, place or the many names of a workshop: two phrases with
     * the same key would be two articles for one search.
     */
    public static function intentKey(string $phrase): string
    {
        return VietnamesePhrase::intent($phrase);
    }

    /** Not one article: no product, material or service named, or nothing left but the product word. */
    private static function tooGeneral(string $phrase, string $intent): bool
    {
        $text = ' '.str_replace(['ba lo', 'cao cap'], ['balo', ''], self::fold($phrase)).' ';

        return ! str_contains($intent, ' ') || preg_match(self::SUBJECT, $text) !== 1;
    }

    /** Names a school or centre, or carries a foreign word that is no known term: most often a customer's product. */
    private static function namesSomebody(string $phrase): bool
    {
        if (preg_match('/(trường|trung tâm|shop|mầm non)\s+(?!Anh|Ngoại|Tiếng|Hợp|Đại|Trung|Tiểu|Mầm)\p{Lu}\p{Ll}+\s+\p{Lu}/u', $phrase) === 1) {
            return true;
        }
        foreach (explode(' ', self::fold($phrase)) as $word) {
            if (self::isForeignName($word)) {
                return true;
            }
        }

        return false;
    }

    /** Neither a Vietnamese syllable nor a known foreign term: most often somebody's name. */
    public static function isForeignName(string $word): bool
    {
        $word = self::fold($word);

        return strlen($word) >= 3 && preg_match('/\d/', $word) !== 1 && preg_match(self::SYLLABLE, $word) !== 1 && ! in_array($word, self::FOREIGN_TERMS, true);
    }

    /**
     * Ranked rows → the order they are taken in: the best row of the topic that is worth most after what the topic
     * already received, those of the approved Master Strategy (the website's role) first. Rows that repeat an intent
     * already taken, that are too general, that name somebody or that may repeat an existing page come last and are marked `last`.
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
            $new = isset($row['phrase']);
            $sense = $new ? self::intentKey($text) : self::fold($text);
            $why = match (true) {
                isset($row['signals']['existing_page']) => 'near_page',
                isset($seen[$sense]) => 'same_search',
                $new && self::tooGeneral($text, $sense) => 'too_general',
                $new && self::namesSomebody($text) => 'names_somebody',
                default => null,
            };
            if ($why !== null) {
                $repeats[] = $row + ['last' => true, 'last_reason' => $why] + ($why === 'same_search' ? ['same_as' => $seen[$sense]] : []);

                continue;
            }
            $seen[$sense] = (int) ($row['object_id'] ?? 0);
            $topic = self::fold((string) ($row['topic'] ?? ''));
            $queues[$topic === '' ? '#'.$i : $topic][] = $row;
        }
        $worth = static fn (array $row): float => (float) $row['score']
            - (isset($row['phrase']) && ($row['signals']['in_strategy'] ?? true) === false ? self::OUTSIDE_STRATEGY_COST : 0.0);
        foreach ($queues as $topic => $queue) {
            usort($queue, static fn (array $a, array $b): int => $worth($b) <=> $worth($a));
            $queues[$topic] = $queue;
        }
        $heap = new \SplPriorityQueue;
        $order = PHP_INT_MAX;
        foreach ($queues as $topic => $queue) {
            $heap->insert([(string) $topic, 0], [$worth($queue[0]), $order--]);
        }
        $out = [];
        while (! $heap->isEmpty()) {
            [$topic, $n] = $heap->extract();
            $out[] = $queues[$topic][$n];
            if (isset($queues[$topic][++$n])) {
                $heap->insert([$topic, $n], [$worth($queues[$topic][$n]) - self::TOPIC_REPEAT_COST * $n, $order--]);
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
            if (is_string($tag) && strtoupper($tag) === 'OUTDATED') {
                return ['code' => 'outdated', 'evidence' => 'Keyword Foundation system tag: '.$tag];
            }
        }
        if (($r['wp_post_type'] ?? null) === 'product') {
            return null; // product pages are rewritten too, from what the page already says
        }
        // "Top 5 mẫu balo …", "… loại nào tốt hơn": a guide that names a brand, not a customer's page.
        $guide = self::isGuideTitle((string) ($r['title'] ?? ''));
        $name = $guide ? null : self::customerIn(($r['title'] ?? '').' '.($r['focus_keyword'] ?? ''));
        $hit = $name !== null ? null : $detector->detect((string) ($r['focus_keyword'] ?? ''), [
            'wp_post_type' => $r['wp_post_type'] ?? null,
            'title' => (string) ($r['title'] ?? ''),
            'seo_focus_keyword' => (string) ($r['focus_keyword'] ?? ''),
        ]);
        if ($guide && $hit !== null && in_array($hit['kind'] ?? $hit['evidence']['entity_kind'] ?? null, ['named_customer_or_sample', 'export_project'], true)) {
            $hit = null;
        }
        // An article that presents one real customer: its facts are theirs, not ours to rewrite.
        if ($name !== null || ($hit !== null && in_array($hit['confidence'] ?? null, ['high', 'medium'], true))) {
            return ['code' => 'case_study', 'evidence' => $name !== null ? 'Bài giới thiệu khách hàng: "'.$name.'"' : (string) ($hit['reason'] ?? 'case study')];
        }

        return null;
    }

    /**
     * The reading of a keyword when only its approved values are at hand (no survey, no earlier strategy).
     *
     * @param  array<string, mixed>  $kf
     * @param  array<string, mixed>  $strategy
     * @return array<string, mixed>
     */
    private static function factFrom(string $phrase, array $kf, KeywordTopicLinker $linker, array $strategy): array
    {
        $relevance = is_string($kf['relevance'] ?? null) ? $kf['relevance'] : null;

        return KeywordStrategyReader::evaluate(['phrase' => $phrase, 'surveyed' => $relevance !== null, 'relevance' => $relevance, 'relevance_from' => 'approved', 'version' => $strategy['version'],
            'group' => is_array($kf['skill_mapping'] ?? null) ? ($kf['skill_mapping']['skill_node_id'] ?? null) : null, 'stored' => array_values(array_filter((array) ($kf['strategy_directions'] ?? []), 'is_string'))],
            $linker, $strategy['directions'] === []);
    }

    /**
     * @param  array<string, mixed>  $r
     * @param  array<string, mixed>  $fact  KeywordStrategyReader row
     * @param  array<string, mixed>  $cls
     * @param  array<string, array{impressions: int, clicks: int, position: ?float}>  $gsc
     * @param  array<string, mixed>  $strategy
     * @return array<string, mixed>
     */
    private function newSignals(string $phrase, array $r, array $fact, array $cls, array $gsc, array $strategy, ?string $topic): array
    {
        $score = 0.0;
        $why = [];
        $relevance = $fact['relevance'];
        if ($relevance !== null && isset(self::RELEVANCE_SCORE[$relevance])) {
            $score += self::RELEVANCE_SCORE[$relevance];
            $why[] = 'KF '.$relevance;
        }
        $match = null;
        if ($fact['topic_id'] !== null) {
            $match = ['direction_id' => $fact['topic_id'], 'name' => $fact['topic_name'], 'audience' => $strategy['directions'][$fact['topic_id']]['audience'] ?? null, 'by' => $fact['basis']]
                + ($fact['match'] !== null ? ['hint' => $fact['match']] : []);
            $score += $fact['basis'] === 'stored' ? 25 : 15;
            $why[] = 'Master Strategy: '.$match['name'];
        } elseif ($fact['in_strategy'] && $strategy['directions'] !== []) {
            $score += 10;
            $why[] = $fact['basis'] === 'several_topics' ? 'Master Strategy: hợp với '.count($fact['candidates']).' chủ đề' : 'Master Strategy: chủ đề lõi';
        }
        $folded = self::fold($phrase);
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
            'strategy_state' => $fact['state'],
            'strategy_match' => $match,
            'strategy_topics' => $fact['candidates'],
            'in_strategy' => $fact['in_strategy'],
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

    /**
     * Same signals for existing pages that could receive an internal link.
     *
     * @param  array<int, array{title: string, focus_keyword: string, wp_post_type?: string}>  $pages  article id => page
     * @return array<int, array{excluded: bool, strategy: ?string, impressions: int}>
     */
    public function linkTargetSignals(int $siteId, array $pages): array
    {
        $strategy = $this->strategy($siteId);
        $kf = $this->assessments($siteId, 'article', array_keys($pages));
        $gsc = $this->gscQueries($siteId);
        $detector = $this->caseStudy ?? app(FoundationCaseStudyDetector::class);
        $out = [];
        foreach ($pages as $id => $p) {
            $folded = self::fold($p['focus_keyword'].' '.$p['title']);
            $match = $this->hintMatch($folded, $strategy);
            $out[$id] = [
                'excluded' => in_array($kf[$id]['relevance'] ?? null, self::EXCLUDE_RELEVANCE, true) || $this->rewriteExclusion($p, $kf[$id] ?? [], $detector) !== null,
                'strategy' => $match['name'] ?? ($this->coreTopicMatch($folded, $strategy) ? 'chủ đề lõi' : null),
                'impressions' => (int) ($gsc[self::fold($p['focus_keyword'])]['impressions'] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * Google demand of a website read against its keyword inventory: what each Topic already receives, and the
     * searches no inventory keyword covers. Evidence for widening the Skill Map; nothing is stored.
     *
     * @return array{days: int, topics: list<array<string, mixed>>, uncovered: list<array<string, mixed>>}
     */
    public function searchDemand(int $siteId, ?string $domain = null, int $limit = 60): array
    {
        $gsc = $this->gscQueries($siteId);
        $topics = [];
        $known = [];
        if ($gsc !== []) {
            $db = DB::connection('omi_seo_ai');
            $rows = $db->table('seo_topic_keywords as tk')->join('keywords as k', 'k.id', '=', 'tk.keyword_id')
                ->where('tk.site_id', $siteId)->get(['k.phrase as phrase', 'tk.topic_id as topic_id'])
                ->concat($db->table('seo_site_keywords as sk')->join('keywords as k', 'k.id', '=', 'sk.keyword_id')
                    ->where('sk.site_id', $siteId)->selectRaw('k.phrase as phrase, NULL as topic_id')->get());
            $names = $db->table('seo_topics')->where('site_id', $siteId)->pluck('name', 'id')->all();
            foreach ($rows as $row) {
                $key = self::fold((string) $row->phrase);
                $hit = $gsc[$key] ?? null;
                if ($hit === null || isset($known[$key])) {
                    continue;
                }
                $known[$key] = true;
                $tid = (int) ($row->topic_id ?? 0);
                if (! isset($names[$tid])) {
                    continue;
                }
                $t = $topics[$tid] ?? ['id' => $tid, 'name' => (string) $names[$tid], 'impressions' => 0, 'clicks' => 0, 'queries' => 0];
                $t['impressions'] += $hit['impressions'];
                $t['clicks'] += $hit['clicks'];
                $t['queries']++;
                $topics[$tid] = $t;
            }
        }
        usort($topics, static fn (array $a, array $b): int => ($b['impressions'] <=> $a['impressions']) ?: ($a['id'] <=> $b['id']));
        $brand = $this->brandTokens($domain);
        $uncovered = [];
        foreach ($gsc as $key => $hit) {
            $key = (string) $key;
            if (isset($known[$key]) || $key === '' || $this->isBrandQuery($key, $brand)) {
                continue;
            }
            $uncovered[] = ['query' => $key] + $hit;
            if (count($uncovered) >= $limit) {
                break;
            }
        }

        return ['days' => self::GSC_DAYS, 'topics' => $topics, 'uncovered' => $uncovered];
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
     * Normalise an active Master Strategy (MasterStrategyService::active shape) for ranking. `topics` keeps the approved
     * topics as they are written, for KeywordTopicLinker.
     *
     * @param  array<string, mixed>|null  $active
     * @return array<string, mixed>
     */
    public function strategyFrom(?array $active): array
    {
        $out = ['version' => null, 'directions' => [], 'core_topics' => [], 'topics' => []];
        if (! is_array($active)) {
            return $out;
        }
        $out['version'] = isset($active['version']) ? (int) $active['version'] : null;
        $body = (array) ($active['body'] ?? []);
        $out['topics'] = array_values((array) ($body['directions'] ?? []));
        foreach ($out['topics'] as $dir) {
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

    /** A list, comparison or how-to title, unless it presents somebody as a customer. */
    public static function isGuideTitle(string $title): bool
    {
        $t = self::fold($title);

        return preg_match('/^(top )?\d+ |\b(top \d+|\d+ mau|cach|huong dan|loai nao|nen chon|nen may|diem danh|lich su|tot hon|dep hon|kinh nghiem|bi quyet|so sanh|danh gia|review)\b/', $t) === 1
            && preg_match('/\b(khach hang|doi tac|dong hanh|hop tac)\b/', $t) !== 1;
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
