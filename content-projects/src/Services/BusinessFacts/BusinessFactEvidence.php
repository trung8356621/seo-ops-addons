<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\BusinessFacts;

use App\Models\Site;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\AiPrompt\Services\BusinessFacts\BusinessClaims;
use Omnichannel\Addons\AiPrompt\Services\BusinessFacts\BusinessFacts;
use Omnichannel\Addons\AiPrompt\Services\SiteDomainPromptContextService;
use Omnichannel\Addons\SearchFoundation\Services\SiteMcp\SiteMcpDraft;

/**
 * What SEO-OPS already holds about a company, filtered for one short look by an agent or a person: the website settings,
 * the Site MCP draft and what the article check found. Read only. It decides nothing: rare values are kept next to
 * frequent ones, and which websites belong together is a suggestion with its reasons.
 */
final class BusinessFactEvidence
{
    private const C = 'omi_seo_ai';

    /** Values of one kind and sentences per value that leave the server. */
    private const VALUES = 16;

    private const SAMPLES = 2;

    /** Pages that speak about the company. SEO-OPS mostly has their address, not their text. */
    private const PAGES = [
        'about' => '/gioi-thieu|ve-chung-toi|lich-su|ho-so-nang-luc|so-do-to-chuc/',
        'contact' => '/^lien-he|dia-chi/',
        'policy' => '/bao-hanh|doi-tra|van-chuyen|giao-hang|quy-trinh|bang-bao-gia|dat-hang|^faq|cau-hoi/',
    ];

    /** Words of a name that say nothing about whose name it is. */
    private const COMMON = '/theo yêu cầu|uy tín|chất lượng|hồ chí minh|hà nội|sài gòn|tp\.?\s*hcm|việt nam|công ty|túi vải|không dệt|vải bố|canvas/iu';

    public function __construct(private readonly SiteDomainPromptContextService $knowledge, private readonly SiteMcpDraft $drafts, private readonly ArticleFactCheck $check) {}

    /**
     * The websites of the person and which of them look like one company. A shared trade is never a reason; “strong” needs
     * two different kinds of match.
     *
     * @param  list<int>  $siteIds
     * @return array{sites: list<array<string, mixed>>, groups: list<array<string, mixed>>}
     */
    public function websites(array $siteIds): array
    {
        $sites = $this->sites($siteIds);
        $marks = $sites->map(fn (Site $s): array => $this->marks($s))->all();
        $group = array_combine(array_keys($marks), array_keys($marks)) ?: [];
        $shared = [];
        foreach ($marks as $a => $mine) {
            foreach ($marks as $b => $other) {
                if ($a >= $b) {
                    continue;
                }
                foreach ($mine as $type => $values) {
                    foreach (array_intersect_key($values, $other[$type]) as $key => $text) {
                        $shared[$a][$type][$key] = $shared[$b][$type][$key] = $text;
                        [$from, $to] = [max($group[$a], $group[$b]), min($group[$a], $group[$b])];
                        $group = array_map(static fn (int $g): int => $g === $from ? $to : $g, $group);
                    }
                }
            }
        }
        $groups = [];
        foreach ($group as $id => $g) {
            if (isset($shared[$id])) {
                $groups[$g][] = ['site_id' => $id, 'strong' => count($shared[$id]) > 1, 'reasons' => array_map(static fn (string $type, array $v): array => ['type' => $type, 'value' => implode(', ', array_slice($v, 0, 3))], array_keys($shared[$id]), $shared[$id])];
            }
        }
        usort($groups, static fn (array $a, array $b): int => count($b) <=> count($a));

        return [
            'sites' => $sites->map(fn (Site $s): array => ['site_id' => (int) $s->id, 'domain' => (string) $s->domain, 'name' => (string) ($this->knowledge->getRawPayloadForSite($s)['company_short_identity'] ?? '')])->values()->all(),
            'groups' => array_map(static fn (array $g): array => ['sites' => $g], $groups),
        ];
    }

    /**
     * @param  list<int>  $siteIds
     * @return array{sites: list<array<string, mixed>>, evidence: list<array<string, mixed>>, more: array<string, int>}
     */
    public function gather(array $siteIds): array
    {
        $out = [];
        $add = static function (int $siteId, string $source, string $title, string $text, array $more = []) use (&$out): void {
            $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
            if ($text === '') {
                return;
            }
            // The same sentence on several websites, or in the settings and the draft, is one piece of evidence.
            $key = ($more['kind'] ?? '').'|'.($more['value'] ?? '').'|'.BusinessFacts::fold($text);
            $out[$key] ??= ['source' => $source, 'title' => $title, 'text' => mb_substr($text, 0, 700), 'site_ids' => [], 'kind' => null, 'value' => null, 'article_id' => null, 'places' => 1] + $more;
            $out[$key] = $more + $out[$key];
            $out[$key]['site_ids'] = array_values(array_unique([...$out[$key]['site_ids'], $siteId]));
        };
        $sites = $this->sites($siteIds);
        foreach ($sites as $id => $site) {
            $official = $this->knowledge->getRawPayloadForSite($site);
            $address = self::address((string) ($official['address'] ?? ''));
            $add($id, 'official', 'Tên doanh nghiệp trong cài đặt website', (string) ($official['company_short_identity'] ?? ''), ['kind' => 'name']);
            $add($id, 'official', 'Mô tả website', (string) ($official['short_description'] ?? ''));
            $add($id, 'official', 'Địa chỉ trong cài đặt website', $address, ['kind' => 'address', 'value' => $address]);
            $draft = $this->drafts->get($site) ?? [];
            // A draft without a name repeats the domain; that is not the name of a company.
            $name = (string) ($draft['site']['company_short_identity'] ?? '');
            $add($id, 'draft', 'Tên trong Site MCP nháp', $name === (string) $site->domain ? '' : $name, ['kind' => 'name']);
            $add($id, 'draft', 'Mô tả trong Site MCP nháp', (string) ($draft['site']['short_description'] ?? ''));
            $add($id, 'draft', 'Tóm tắt trong Site MCP nháp', (string) ($draft['content_context']['business_summary'] ?? ''));
        }
        $more = [];
        foreach ($this->check->seen($siteIds, 1, 8, 2000) as $kind => $values) {
            $values = $this->merged((string) $kind, $values);
            foreach ($values as $i => $v) {
                if ($i >= self::VALUES) {
                    $more[$kind] = ($more[$kind] ?? 0) + 1;

                    continue;
                }
                foreach (array_slice($v['samples'], 0, self::SAMPLES) as $s) {
                    $add((int) $s['site_id'], 'article', $s['title'].($s['place'] === 'faq' ? ' · FAQ' : ($s['heading'] !== '' ? ' · '.$s['heading'] : '')), (string) $s['quote'], ['kind' => $kind, 'value' => $v['value'], 'article_id' => $s['article_id'], 'places' => $v['articles']]);
                }
            }
        }

        return [
            'sites' => $sites->map(function (Site $s): array {
                $sum = $this->check->summary([(int) $s->id], null);

                return ['site_id' => (int) $s->id, 'domain' => (string) $s->domain, 'checked' => $sum['checked'], 'readable' => $this->check->readable((int) $s->id), 'pages' => $this->pages($s)];
            })->values()->all(),
            'evidence' => array_values($out),
            'more' => $more,
        ];
    }

    /**
     * One line per figure (“100 cái”, “100 túi”) and per house number, with sentences of different websites first. Left
     * out: what only stands in the website settings, which are evidence already, the years of one person, and a promise
     * without the figure its kind needs.
     *
     * @param  list<array{value: string, articles: int, samples: list<array<string, mixed>>}>  $values
     * @return list<array{value: string, articles: int, samples: list<array<string, mixed>>}>
     */
    private function merged(string $kind, array $values): array
    {
        $out = [];
        foreach ($values as $v) {
            $samples = array_values(array_filter($v['samples'], static fn (array $s): bool => $s['article_id'] !== null && $s['message'] !== BusinessClaims::PERSON_YEARS));
            $figure = BusinessFacts::measure($kind, $v['value']);
            if ($samples === [] || ($figure === null && BusinessFacts::KINDS[$kind]['unit'] !== null && preg_match('/thập (?:kỷ|kỉ|niên)/iu', $v['value']) !== 1)) {
                continue;
            }
            $house = $kind === 'address' ? BusinessClaims::house(BusinessFacts::fold($v['value'])) : null;
            $key = $figure !== null ? implode('-', $figure) : ($house !== null ? implode('|', $house) : BusinessFacts::fold($v['value']));
            $out[$key] ??= ['value' => $v['value'], 'articles' => 0, 'samples' => []];
            $out[$key]['articles'] += $v['articles'];
            array_push($out[$key]['samples'], ...$samples);
        }
        foreach ($out as &$v) {
            $sites = [];
            foreach ($v['samples'] as $i => $s) {
                $sites[$s['site_id']] = ($sites[$s['site_id']] ?? 0) + 1;
                $v['samples'][$i]['turn'] = $sites[$s['site_id']];
            }
            usort($v['samples'], static fn (array $a, array $b): int => $a['turn'] <=> $b['turn']);
        }
        unset($v);
        usort($out, static fn (array $a, array $b): int => $b['articles'] <=> $a['articles']);

        return $out;
    }

    /**
     * Addresses of the pages worth reading, at most eight: about, contact, policies, two products.
     *
     * @return list<array{type: string, title: string, url: string}>
     */
    private function pages(Site $site): array
    {
        $host = preg_replace('/^www\./', '', (string) $site->domain);
        $rows = static fn (string $type) => DB::connection(self::C)->table('articles as a')
            ->join('article_meta as t', static fn ($j) => $j->on('t.article_id', '=', 'a.id')->where('t.meta_key', 'wp_post_type')->where('t.meta_value', $type))
            ->join('article_meta as u', static fn ($j) => $j->on('u.article_id', '=', 'a.id')->where('u.meta_key', 'wp_permalink'))
            ->where('a.site_id', (int) $site->id)->whereNull('a.deleted_at')->whereIn('a.status', ['publish', 'published']);
        $found = ['about' => [], 'contact' => [], 'policy' => []];
        foreach ($rows('page')->orderBy('a.id')->limit(300)->get(['a.slug', 'a.title', 'u.meta_value as url']) as $p) {
            foreach (self::PAGES as $type => $pattern) {
                if (preg_match($pattern, (string) $p->slug) === 1) {
                    $found[$type][] = ['type' => $type, 'title' => (string) $p->title, 'url' => (string) $p->url];
                    break;
                }
            }
        }
        $products = $rows('product')->where('u.meta_value', 'not like', '%/en/%')->orderByDesc('a.id')->limit(2)->get(['a.title', 'u.meta_value as url'])
            ->map(static fn (object $p): array => ['type' => 'product', 'title' => (string) $p->title, 'url' => (string) $p->url])->all();
        $all = [...array_slice($found['about'], 0, 2), ...array_slice($found['contact'], 0, 1), ...array_slice($found['policy'], 0, 3), ...$products];

        return array_values(array_filter($all, static fn (array $p): bool => preg_replace('/^www\./', '', (string) parse_url($p['url'], PHP_URL_HOST)) === $host));
    }

    /**
     * What could tie a website to another one: type => comparable value => text for people.
     *
     * @return array{phone: array<string, string>, email: array<string, string>, address: array<string, string>, name: array<string, string>}
     */
    private function marks(Site $site): array
    {
        $official = $this->knowledge->getRawPayloadForSite($site);
        $draft = $this->drafts->get($site) ?? [];
        $value = static fn (mixed $row): string => trim((string) (is_array($row) ? ($row['value'] ?? '') : $row));
        $out = ['phone' => [], 'email' => [], 'address' => [], 'name' => []];
        foreach ([...(array) ($official['phones'] ?? []), ...(array) ($draft['contact']['phones'] ?? [])] as $row) {
            $digits = preg_replace('/^84(?=\d{9}$)/', '0', preg_replace('/\D+/', '', $value($row)) ?? '') ?? '';
            if (strlen($digits) >= 9) {
                $out['phone'][$digits] = $digits;
            }
        }
        foreach ([...(array) ($official['emails'] ?? []), ...(array) ($draft['contact']['emails'] ?? [])] as $row) {
            $email = mb_strtolower($value($row));
            if (str_contains($email, '@')) {
                $out['email'][$email] = $email;
            }
        }
        $address = self::address((string) ($official['address'] ?? ''));
        $house = BusinessClaims::house(BusinessFacts::fold($address));
        if ($house !== null) {
            $out['address'][implode('|', $house)] = $address;
        }
        $texts = [(string) ($official['company_short_identity'] ?? ''), (string) ($official['short_description'] ?? '')];
        foreach (preg_split('/[|,;.–-]/u', implode('|', $texts)) ?: [] as $part) {
            // “Công ty may ba lô túi xách Hợp Phát” → “Hợp Phát”: what is left of a name written with capitals.
            $core = trim(preg_replace(self::COMMON, ' ', BusinessClaims::aliases([$part])[1] ?? '') ?? '');
            if (preg_match('/^\p{Lu}[\p{Ll}\p{M}]+(?:\s+\p{Lu}[\p{Ll}\p{M}]+)+/u', $core, $m) === 1 && mb_strlen($m[0]) <= 40) {
                $out['name'][BusinessFacts::fold($m[0])] = $m[0];
            }
        }

        return $out;
    }

    private static function address(string $text): string
    {
        return trim(preg_replace('/^\s*địa chỉ\s*:\s*/iu', '', $text) ?? '');
    }

    /**
     * @param  list<int>  $siteIds
     * @return Collection<int, Site>
     */
    private function sites(array $siteIds): Collection
    {
        return Site::query()->with('metas')->whereIn('id', $siteIds)->orderBy('id')->get()->keyBy(static fn (Site $s): int => (int) $s->id)->toBase();
    }
}
