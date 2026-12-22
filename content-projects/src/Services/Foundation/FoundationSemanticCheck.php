<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

/**
 * Does the evidence at hand support an Audit proposal? Runs before Auto Allow, on data the system already has:
 * Industry Match, Website Topics, Canonical Tags, the page the Keyword is the SEO target of, the current Topic and
 * equal Keywords. Pure: the caller loads the context (FoundationSemanticEvidence).
 *
 * verified = enough evidence · corrected = the proposal was wrong and the right one is certain ·
 * agent = the Agent has to look again (never an Owner queue). Missing sources are not an error.
 */
final class FoundationSemanticCheck
{
    public const VERSION = 'kf.semantic_check.v2';

    public const LABELS = [
        'topic_from_tag_only' => 'Topic được suy từ một Tag, chưa có căn cứ trong Keyword hoặc trang',
        'topic_not_supported' => 'Keyword và trang chưa cho thấy thuộc Topic đề xuất',
        'other_topic_fits_better' => 'Một Topic khác của website khớp hơn',
        'page_fits_other_topic' => 'Trang đang SEO nghiêng về Topic khác',
        'page_already_in_topic' => 'Keyword có trang đang SEO và đang thuộc Topic khác',
        'different_product' => 'Loại sản phẩm trong Keyword khác Topic',
        'no_industry_link' => 'Chưa có liên hệ với sản phẩm trong hồ sơ ngành',
        'too_broad' => 'Keyword quá rộng',
        'other_subject' => 'Đối tượng chính của Keyword khác Topic',
        'text_error_not_junk' => 'Lỗi chữ, không phải từ rác',
        'quarantine_has_industry_term' => 'Đề xuất Cách ly nhưng Keyword thuộc ngành',
        'low_confidence' => 'Agent tự báo độ tin cậy thấp',
        'agent_and_tag_only' => 'Agent và Tag cùng chọn Topic, nhưng Keyword và trang chưa cho thấy đủ',
        'topic_adds_claim' => 'Topic nói về giá hoặc phân khúc mà Keyword và trang không nhắc tới',
        'intent_not_shown' => 'Topic về dịch vụ đặt may, nhưng Keyword và trang chưa cho thấy ý định đó',
        'commercial_not_junk' => 'Đề xuất Cách ly nhưng Keyword có dấu hiệu thương mại',
        'unclear_meaning' => 'Lượt khảo sát chưa hiểu rõ Keyword',
    ];

    /** Codes that still stand when the Agent repeats the same choice: its confidence does not answer them. */
    public const NOT_ANSWERED_BY_REVIEW = ['different_product', 'topic_adds_claim', 'intent_not_shown', 'quarantine_has_industry_term', 'commercial_not_junk', 'text_error_not_junk'];

    /** Price or segment a Topic may promise. Language level: a phrase only belongs there when it says so itself. */
    private const CLAIMS = [['giá rẻ', 'rẻ', 'giá tốt', 'giá thấp', 'tiết kiệm'], ['cao cấp', 'hạng sang', 'sang trọng', 'luxury', 'premium']];

    /** Someone wants to buy, order, make or supply something. */
    private const TRADE = ['xưởng', 'nhà máy', 'cơ sở', 'công ty', 'doanh nghiệp', 'may', 'sản xuất', 'gia công', 'đặt hàng', 'đặt', 'in', 'thêu', 'mua', 'bán', 'báo giá', 'giá', 'sỉ', 'cung cấp', 'nhà cung cấp', 'đại lý', 'dịch vụ', 'theo yêu cầu', 'số lượng'];

    /** The part of TRADE that asks for making to order; a Topic named with one of these is a service Topic. */
    private const SERVICE = ['xưởng', 'nhà máy', 'cơ sở', 'công ty', 'may', 'sản xuất', 'gia công', 'đặt hàng', 'đặt', 'cung cấp', 'nhà cung cấp', 'dịch vụ', 'theo yêu cầu', 'số lượng', 'sỉ', 'báo giá'];

    /**
     * Words of trade and of asking: they never tell which product or Topic a phrase is about. Language level, the same
     * for every website; products, materials and services come from the Industry Match.
     */
    private const SOFT = ['xưởng', 'nhà máy', 'cơ sở', 'công ty', 'doanh nghiệp', 'may mặc', 'may', 'sản xuất', 'gia công', 'đặt hàng', 'đặt', 'làm', 'dịch vụ', 'đơn vị', 'nơi', 'chỗ', 'địa chỉ',
        'cách', 'hướng dẫn', 'quy trình', 'kinh nghiệm', 'bí quyết', 'mẹo', 'lựa chọn', 'chọn', 'tìm kiếm', 'tìm hiểu', 'tìm', 'phân tích', 'so sánh', 'tư vấn', 'tiêu chí', 'lưu ý', 'thiết kế',
        'mẫu', 'các', 'những', 'loại', 'theo yêu cầu', 'số lượng', 'chất lượng cao', 'chất lượng', 'lớn', 'nhỏ', 'ít', 'uy tín', 'chuyên nghiệp', 'trực tiếp', 'tốt', 'nhất', 'đẹp', 'mới', 'phổ biến', 'độc quyền',
        'tại đây', 'tại', 'ở', 'trên', 'trong', 'tphcm', 'tp hcm', 'hcm', 'là gì', 'là', 'gì', 'và', 'hay', 'hoặc', 'vs', 'cho', 'của', 'với', 'từ', 'để', 'khi', 'tại sao', 'vì sao', 'nên', 'thế nào', 'như', 'bao nhiêu',
        'xem thêm', 'chi tiết', 'liên hệ', 'ứng dụng', 'giá sỉ', 'sỉ', 'lẻ', 'tổng hợp'];

    /** Same people or same thing in everyday Vietnamese; a longer entry is found first. */
    private const SAME = [
        ['trẻ em', 'em bé', 'trẻ nhỏ', 'thiếu nhi', 'bé', 'trẻ'],
        ['anh ngữ', 'ngoại ngữ', 'tiếng anh', 'anh văn'],
        ['học sinh', 'tiểu học', 'thcs', 'thpt', 'trường học', 'học đường', 'đi học'],
        ['mầm non', 'mẫu giáo'],
    ];

    /** @var array<int, array{name: string, tokens: list<string>, core: list<string>, forms: list<list<string>>}> */
    private array $topics = [];

    /** @var array<string, true> words that name a product (balo, túi …) */
    private array $products = [];

    /** @var array<string, true> words that name a product or a material */
    private array $heads = [];

    /** @var list<list<string>> meaning words of every product, material, service and feature of the industry */
    private array $terms = [];

    /** @var array<string, list<list<string>>> joined core tokens of a name => core tokens of its synonyms */
    private array $synonyms = [];

    private bool $hasIndustry;

    /**
     * @param  array<int, string>  $topics  Website Topic id => name
     * @param  array<int, array<int, string>>  $topicTags  Website Topic id => Canonical Tag id => label
     * @param  array<string, mixed>|null  $match  active Industry Match context
     * @param  array<string, array{ref: string, topic_id: int}>  $twins  exact text => a sound Keyword with that text and its Topic
     */
    public function __construct(array $topics, private readonly array $topicTags, ?array $match, private readonly KeywordTextRepair $text, private array $twins = [])
    {
        $this->loadIndustry($match);
        foreach ($topics as $id => $name) {
            $core = $this->core(KeywordTextRepair::tokens($name));
            if ($core === []) {
                continue;
            }
            $forms = [$core, ...($this->synonyms[self::key($core)] ?? [])];
            foreach ($topicTags[$id] ?? [] as $label) {
                $tagCore = $this->core(KeywordTextRepair::tokens($label));
                if ($tagCore !== [] && array_diff($core, $tagCore) === []) {
                    $forms[] = $tagCore; // a Tag may add detail to a Topic, never widen it
                }
            }
            $this->topics[$id] = ['name' => $name, 'tokens' => KeywordTextRepair::tokens($name), 'core' => $core, 'forms' => $forms];
        }
    }

    /**
     * @param  array<string, mixed>  $p  stored proposal
     * @param  array{topic_id?: ?int, live_target?: bool, title?: ?string, url?: ?string, flags?: list<string>}  $row
     * @return array{version: string, verdict: string, codes: list<string>, text: string, repairs: list<array<string, string>>, evidence: list<string>, candidates: list<int>, correction?: array<string, mixed>}
     */
    public function check(string $phrase, string $decision, array $p, array $row = []): array
    {
        $fix = $this->text->repair($phrase);
        $page = $this->page($row);
        $out = ['version' => self::VERSION, 'verdict' => 'verified', 'codes' => [], 'text' => $fix['text'], 'repairs' => $fix['repairs'], 'evidence' => [],
            'candidates' => array_slice(array_keys($this->fits($fix['tokens']) + ($page !== null ? $this->fits($page) : [])), 0, 5)];

        return $decision === 'quarantine' ? $this->quarantine($out, $fix, $p, $row) : $this->topic($out, $fix, $page, $p, $row);
    }

    /** This Keyword now has a sound Topic: a damaged copy of the same text checked later follows it. */
    public function settle(string $phrase, string $ref, int $topicId): void
    {
        if ($topicId > 0) {
            $this->twins[implode(' ', KeywordTextRepair::tokens($phrase))] ??= ['ref' => $ref, 'topic_id' => $topicId];
        }
    }

    /** @param array<string, mixed> $out */
    private function topic(array $out, array $fix, ?array $page, array $p, array $row): array
    {
        $id = FoundationReviewModel::isTopicRef($p['topic_ref'] ?? null) ? (int) substr((string) $p['topic_ref'], 6) : 0;
        $topic = $this->topics[$id] ?? null;
        if ($topic === null) {
            return $this->agent($out, 'topic_not_supported');
        }
        $tokens = $fix['tokens'];
        $derived = ($p['topic_source'] ?? null) === SiteFoundationService::TOPIC_SOURCE_CANONICAL_TAG;
        $inText = $this->covers($tokens, $topic);
        $inPage = $page !== null && $this->covers($page, $topic);
        $pageFits = $page === null ? [] : $this->fits($page);
        $core = $this->core($tokens);
        $own = array_values(array_filter($core, fn (string $w): bool => ! isset($this->products[$w])));

        if ($inText) {
            $out['evidence'][] = 'keyword';
        }
        if ($inPage) {
            $out['evidence'][] = 'page';
        }
        if ($this->hasIndustry && ! $this->inIndustry($tokens) && ($page === null || ! $this->inIndustry($page))) {
            $out['codes'][] = 'no_industry_link';
        }
        if ($own === [] && count($core) === 1 && ! $this->hasTrade($tokens)) {
            $out['codes'][] = 'too_broad';
        }
        $products = array_values(array_intersect($core, array_keys($this->products)));
        $topicProducts = array_values(array_intersect($topic['core'], array_keys($this->products)));
        if (! $inText && $products !== [] && $topicProducts !== [] && array_intersect($products, $topicProducts) === []) {
            $out['codes'][] = 'different_product';
        }
        if ($this->betterTopic($tokens, $id, $inText, $derived)) {
            $out['codes'][] = 'other_topic_fits_better';
        }
        if ($page !== null && ! $inPage && $pageFits !== [] && $this->size($id) < max($pageFits)) {
            $out['codes'][] = 'page_fits_other_topic';
        }
        if ($this->startsElsewhere($tokens, $topic)) {
            $out['codes'][] = 'other_subject';
        }
        $said = [...$tokens, ' ', ...($page ?? [])];
        foreach (self::CLAIMS as $words) {
            if (self::hasAny($topic['tokens'], $words) && ! self::hasAny($said, $words)) {
                $out['codes'][] = 'topic_adds_claim';
                break;
            }
        }
        // A general service Topic ("Gia công balo") covers every product of that kind, so only the intent sets it apart:
        // a phrase that brings its own detail and never asks for making has to show that intent, or its page has to.
        if ($own !== [] && array_diff($topic['core'], array_keys($this->products)) === [] && self::hasAny($topic['tokens'], self::SERVICE) && ! self::hasAny($said, self::SERVICE)) {
            $out['codes'][] = 'intent_not_shown';
        }
        $current = (int) ($row['topic_id'] ?? 0);
        if ($current > 0 && $current !== $id && ($row['live_target'] ?? false) && ! ($inPage && ! isset($pageFits[$current]))) {
            $out['codes'][] = 'page_already_in_topic'; // moving a ranking page needs the page itself to say so
        }
        if ($out['codes'] === [] && ! $inText && ! $inPage) {
            // The Agent naming a Topic and tagging the Keyword for it is one opinion told twice, not evidence.
            $out['codes'][] = $derived ? 'topic_from_tag_only' : ($this->taggedFor($id, $p) ? 'agent_and_tag_only' : 'topic_not_supported');
        }
        if ($current === 0) {
            $out['evidence'][] = 'no_previous_topic';
        }
        if ($out['codes'] !== []) {
            $out['verdict'] = 'agent';
        }

        return $out;
    }

    /** @param array<string, mixed> $out */
    private function quarantine(array $out, array $fix, array $p, array $row): array
    {
        $tokens = $fix['tokens'];
        $damaged = KeywordTextRepair::isDamaged($fix);
        $means = $this->inIndustry($tokens);
        if (! $damaged) {
            $flags = array_diff($row['flags'] ?? [], ['MALFORMED_TEXT', 'ENCODING_ERROR']); // a damaged text alone proves nothing
            if ($means && $flags === [] && $this->core($tokens) !== []) {
                return $this->agent($out, 'quarantine_has_industry_term');
            }
            if ($flags === [] && self::hasAny($tokens, self::TRADE)) {
                return $this->agent($out, 'commercial_not_junk'); // a buyer's phrase near the industry; certainty alone does not make it junk
            }
            $out['evidence'][] = $means ? 'semantic_engine' : 'no_industry_term';

            return $out;
        }
        $current = (int) ($row['topic_id'] ?? 0);
        $twin = $fix['unresolved'] === [] ? ($this->twins[$fix['text']] ?? null) : null;
        $target = $current > 0 && isset($this->topics[$current]) && $this->covers($tokens, $this->topics[$current]) ? $current : (int) ($twin['topic_id'] ?? 0);
        if ($target === 0 && $means && $fix['unresolved'] === []) {
            $target = $this->onlyBest($tokens);
            $blank = ['verdict' => 'verified', 'codes' => [], 'evidence' => []];
            if ($target > 0 && $this->topic($blank + $out, $fix, null, ['topic_ref' => 'topic:'.$target], [])['codes'] !== []) {
                $target = 0; // the repaired text has to earn the Topic like any other Keyword
            }
        }
        if ($target === 0) {
            return $this->agent($out, 'text_error_not_junk');
        }
        $out['verdict'] = 'corrected';
        $out['codes'][] = 'text_error_not_junk';
        $out['evidence'][] = $target === $current ? 'current_topic' : ($twin !== null ? 'same_keyword' : 'keyword');
        $out['correction'] = array_filter(['decision' => 'keep', 'topic_ref' => $target === $current ? null : 'topic:'.$target, 'canonical_phrase' => $fix['text'], 'canonical_ref' => $twin['ref'] ?? null],
            static fn ($v): bool => $v !== null);

        return $out;
    }

    /** @param array<string, mixed> $out */
    private function agent(array $out, string $code): array
    {
        return ['verdict' => 'agent', 'codes' => [$code]] + $out;
    }

    /** @return array<int, int> Topics whose own name is fully in the text (synonyms do not count) => how many meaning words */
    private function fits(array $tokens): array
    {
        $out = [];
        $have = $this->widen($tokens);
        foreach ($this->topics as $id => $t) {
            if (array_diff($t['core'], $have) === []) {
                $out[$id] = count($t['core']);
            }
        }
        arsort($out);

        return $out;
    }

    private function onlyBest(array $tokens): int
    {
        $fits = $this->fits($tokens);
        $best = array_keys($fits, $fits === [] ? 0 : max($fits), true);

        return count($best) === 1 ? $best[0] : 0;
    }

    private function betterTopic(array $tokens, int $id, bool $inText, bool $derived): bool
    {
        foreach ($this->fits($tokens) as $other => $size) {
            if ($other !== $id && self::key($this->topics[$other]['core']) !== self::key($this->topics[$id]['core'])
                && ($inText ? $size > $this->size($id) || ($derived && $size > 1 && $size === $this->size($id)) : $size > 1)) {
                return true;
            }
        }

        return false;
    }

    private function size(int $id): int
    {
        return count($this->topics[$id]['core'] ?? []);
    }

    /** @param array{core: list<string>, forms: list<list<string>>} $topic */
    private function covers(array $tokens, array $topic): bool
    {
        $have = $this->widen($tokens);
        foreach ($topic['forms'] as $form) {
            if (array_diff($form, $have) === []) {
                return true;
            }
        }

        return false;
    }

    /** Two or more meaning words before anything the Topic is about: the phrase is about something else. */
    private function startsElsewhere(array $tokens, array $topic): bool
    {
        $about = array_merge(...$topic['forms']);
        foreach ($core = $this->core($tokens) as $i => $w) {
            if (in_array($w, $about, true) || $this->sameAt($core, $i) !== null) {
                return $i >= 2;
            }
        }

        return false;
    }

    private function taggedFor(int $topicId, array $p): bool
    {
        return array_intersect(array_map('intval', array_keys($this->topicTags[$topicId] ?? [])), array_map('intval', (array) ($p['range_tag_ids'] ?? []))) !== [];
    }

    /** @param list<string> $tokens @param list<string> $phrases */
    private static function hasAny(array $tokens, array $phrases): bool
    {
        $text = ' '.implode(' ', $tokens).' ';
        foreach ($phrases as $p) {
            if (str_contains($text, ' '.$p.' ')) {
                return true;
            }
        }

        return false;
    }

    private function hasTrade(array $tokens): bool
    {
        return count(array_intersect($tokens, ['may', 'xưởng', 'xuất', 'công', 'đặt', 'làm', 'thiết'])) > 0;
    }

    private function inIndustry(array $tokens): bool
    {
        if (array_intersect($tokens, array_keys($this->heads)) !== []) {
            return true;
        }
        foreach ($this->terms as $term) {
            if (array_diff($term, $tokens) === []) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function core(array $tokens): array
    {
        $out = [];
        for ($i = 0, $n = count($tokens); $i < $n;) {
            foreach ([3, 2, 1] as $len) {
                if ($i + $len <= $n && in_array(implode(' ', array_slice($tokens, $i, $len)), self::SOFT, true)) {
                    $i += $len;

                    continue 2;
                }
            }
            $out[] = $tokens[$i++];
        }

        return array_values(array_unique($out));
    }

    /** The words of the text plus their everyday equivalents. @return list<string> */
    private function widen(array $tokens): array
    {
        $out = $tokens;
        foreach (array_keys($tokens) as $i) {
            if (($group = $this->sameAt($tokens, $i)) !== null) {
                foreach ($group as $phrase) {
                    array_push($out, ...explode(' ', $phrase));
                }
            }
        }
        if (in_array('lớp', $tokens, true) || $this->isSchool($tokens)) {
            array_push($out, 'học', 'sinh');
        }

        return array_values(array_unique($out));
    }

    /** @return list<string>|null */
    private function sameAt(array $tokens, int $i): ?array
    {
        foreach (self::SAME as $group) {
            foreach ($group as $phrase) {
                $w = explode(' ', $phrase);
                if (array_slice($tokens, $i, count($w)) === $w) {
                    return $group;
                }
            }
        }

        return null;
    }

    /** "trường Khánh An" is a school; "thị trường", "môi trường" and "thương trường" are not. */
    private function isSchool(array $tokens): bool
    {
        foreach (array_keys($tokens, 'trường', true) as $i) {
            if (! in_array($tokens[$i - 1] ?? '', ['thị', 'môi', 'thương', 'công', 'hiện', 'lập'], true)) {
                return true;
            }
        }

        return false;
    }

    /** Title and slug of the page this Keyword is the SEO target of; the home page says nothing about one Topic. */
    private function page(array $row): ?array
    {
        $title = trim((string) ($row['title'] ?? ''));
        if ($title !== '') {
            return $this->text->repair($title)['tokens'];
        }
        $path = trim((string) parse_url((string) ($row['url'] ?? ''), PHP_URL_PATH), '/');

        return $path === '' ? null : $this->text->fromSlug((string) preg_replace('/\.html?$/', '', basename($path)));
    }

    /** @param array<string, mixed>|null $match */
    private function loadIndustry(?array $match): void
    {
        $axes = (array) ($match['taxonomy'] ?? []) + ['generic_cores' => $match['topic_rules']['generic_cores'] ?? [], 'service_intent_terms' => $match['topic_rules']['service_intent_terms'] ?? [], 'aliases' => $match['aliases'] ?? []];
        $first = ['product' => [], 'material' => []];
        foreach ($axes as $axis => $rows) {
            if (in_array($axis, ['audiences', 'use_cases'], true)) {
                continue; // who buys and why is not what the product is
            }
            foreach ((array) $rows as $r) {
                if (! is_array($r) || trim((string) ($r['canonical'] ?? '')) === '') {
                    continue;
                }
                $canonical = $this->core(KeywordTextRepair::tokens((string) $r['canonical']));
                foreach ([(string) $r['canonical'], ...array_map('strval', (array) ($r['aliases'] ?? []))] as $name) {
                    $t = KeywordTextRepair::tokens($name);
                    $c = $this->core($t);
                    if ($c === []) {
                        continue;
                    }
                    if (in_array($axis, ['products', 'materials'], true)) {
                        $kind = $axis === 'products' ? 'product' : 'material';
                        $first[$kind][$c[0]] = ($first[$kind][$c[0]] ?? 0) + 1;
                    }
                    $this->terms[] = $c;
                    if ($canonical !== [] && $axis === 'products' && $name !== $r['canonical']
                        && in_array(IndustryTaxonomyRelations::relation((string) $r['canonical'], $name), ['variant', 'synonym'], true)
                        && $c[0] === $canonical[0] && count($c) > 1 && self::key($c) !== self::key($canonical)) {
                        $this->synonyms[self::key($canonical)][] = $c;
                    }
                }
            }
        }
        // A word that opens several names is a kind of product or material; a word seen once is a detail.
        $named = static fn (array $n, int $share): array => array_fill_keys(array_map('strval', array_keys(array_filter($n, static fn (int $v): bool => ($v > 1 || array_sum($n) < 20) && $v * $share >= array_sum($n)))), true);
        $this->products = $named($first['product'], 40);
        $this->heads = $this->products + $named($first['material'], 10);
        $this->hasIndustry = $this->heads !== [];
    }

    private static function key(array $core): string
    {
        sort($core);

        return implode(' ', $core);
    }
}
