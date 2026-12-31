<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\BusinessFacts;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\AiPrompt\Services\BusinessFacts\BusinessClaims;
use Omnichannel\Addons\AiPrompt\Services\BusinessFacts\BusinessFactVersions;
use Omnichannel\Addons\AiPrompt\Services\SiteDomainPromptContextService;
use Omnichannel\Addons\Content\Models\ArticleMeta;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoArticleRelease;

/**
 * Checks articles against the business facts of their website and keeps the last result with the article. It never
 * changes an article, its score or its state: a result is a note for people, no gate reads it.
 *
 * Two metas: STATE is one short line for counting many articles, ROWS holds the sentences.
 */
final class ArticleFactCheck
{
    public const STATE = 'business_fact_state';

    public const ROWS = 'business_fact_check';

    private const C = 'omi_seo_ai';

    /** @var array<int, array{names: list<string>, facts: list<array<string, mixed>>, ref: ?string}> */
    private array $sites = [];

    public function __construct(private readonly BusinessFactVersions $facts, private readonly SiteDomainPromptContextService $knowledge) {}

    /** The confirmed facts a website uses, e.g. “hop-phat@3”, or null when no business is chosen for it. */
    public function ref(SeoArticle $article): ?string
    {
        return $this->site($article)['ref'];
    }

    /**
     * @return list<array<string, mixed>> what {@see BusinessClaims::check()} finds in this text and the FAQ of the article
     */
    public function rows(SeoArticle $article, string $html): array
    {
        $site = $this->site($article);

        return BusinessClaims::check($html, $article->resolveFaqs(), $site['names'], $site['facts']);
    }

    /** Checks the stored article and keeps the result. null: the text is only on WordPress, or there is none yet. */
    public function store(SeoArticle $article): ?array
    {
        $html = (string) $article->body;
        if (trim($html) === '') {
            // After a sync SEO-OPS empties the text; the last release still has it. Nothing is fetched from the website.
            $html = (string) SeoArticleRelease::query()->where('article_id', (int) $article->id)->where('body', '!=', '')->orderByDesc('number')->value('body');
        }
        if (trim($html) === '') {
            return null;
        }
        $rows = $this->rows($article, $html);
        $count = array_count_values(array_column($rows, 'level')) + ['red' => 0, 'yellow' => 0];
        $state = implode('|', [$this->ref($article) ?? '', $count['red'], $count['yellow'], now()->utc()->format('Y-m-d H:i:s')]);
        foreach ([self::STATE => $state, self::ROWS => (string) json_encode(array_slice($rows, 0, 40), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)] as $key => $value) {
            ArticleMeta::query()->updateOrCreate(['article_id' => (int) $article->id, 'meta_key' => $key], ['meta_value' => $value]);
        }

        return ['red' => $count['red'], 'yellow' => $count['yellow']];
    }

    /** After an article was written or corrected. The article is saved already: a failure here must not reach the writer. */
    public function refresh(int $articleId): void
    {
        try {
            $article = SeoArticle::query()->with('site')->find($articleId);
            if ($article instanceof SeoArticle && $this->ref($article) !== null) {
                $this->store($article);
            }
        } catch (\Throwable $e) {
            Log::warning('business_facts.check_failed', ['article_id' => $articleId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * One step of a scan somebody started: the next articles after $after. $ids limits it to those articles, $month
     * ("2027-01") to those of that month's content plan, $withText to those SEO-OPS has a text of.
     *
     * @param  list<int>  $siteIds
     * @param  list<int>  $ids
     * @return array{checked: int, unread: int, red: int, yellow: int, total: int, next: ?int}
     */
    public function scan(array $siteIds, int $after = 0, int $limit = 100, array $ids = [], string $month = '', bool $withText = false): array
    {
        $query = SeoArticle::query()->whereIn('site_id', $siteIds)->when($withText, self::hasText(...))
            ->when($ids !== [], static fn ($q) => $q->whereIn('id', $ids))
            ->when($month !== '', fn ($q) => $q->whereIn('id', $this->ofMonth($siteIds, $month)));
        $out = ['checked' => 0, 'unread' => 0, 'red' => 0, 'yellow' => 0, 'total' => (clone $query)->count(), 'next' => null];
        $articles = $query->with(['site', 'faqs'])->where('id', '>', $after)->orderBy('id')->limit($limit)->get();
        foreach ($articles as $article) {
            $result = $this->store($article);
            $out[$result === null ? 'unread' : 'checked']++;
            $out['red'] += ($result['red'] ?? 0) > 0 ? 1 : 0;
            $out['yellow'] += ($result['yellow'] ?? 0) > 0 && $result['red'] === 0 ? 1 : 0;
        }
        $out['next'] = $articles->count() === $limit ? (int) $articles->last()->id : null;

        return $out;
    }

    /** How many articles of a website a scan could read: the text is here or in a release. */
    public function readable(int $siteId): int
    {
        return self::hasText(SeoArticle::query()->where('site_id', $siteId))->count();
    }

    private static function hasText(\Illuminate\Database\Eloquent\Builder $q): \Illuminate\Database\Eloquent\Builder
    {
        return $q->where(static fn ($w) => $w->where('body', '!=', '')->orWhereIn('id', SeoArticleRelease::query()->where('body', '!=', '')->select('article_id')));
    }

    /**
     * Counts of the stored results; no article is read. "old" = checked with another version of the facts, or changed
     * since the check.
     *
     * @param  list<int>  $siteIds
     * @return array{articles: int, checked: int, red: int, yellow: int, old: int, last_at: ?string}
     */
    public function summary(array $siteIds, ?string $ref): array
    {
        $out = ['articles' => $siteIds === [] ? 0 : SeoArticle::query()->whereIn('site_id', $siteIds)->count(), 'checked' => 0, 'red' => 0, 'yellow' => 0, 'old' => 0, 'last_at' => null];
        foreach ($this->states($siteIds) as $s) {
            $out['checked']++;
            $out['red'] += $s['red'] > 0 ? 1 : 0;
            $out['yellow'] += $s['red'] === 0 && $s['yellow'] > 0 ? 1 : 0;
            $out['old'] += $s['ref'] !== $ref || $s['changed'] ? 1 : 0;
            $out['last_at'] = max($out['last_at'] ?? '', $s['at']) ?: null;
        }

        return $out;
    }

    /**
     * Articles with a warning, the clearly wrong ones first.
     *
     * @param  list<int>  $siteIds
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function articles(array $siteIds, string $level = '', string $kind = '', int $page = 1, string $month = '', int $per = 20): array
    {
        $only = $month === '' ? null : array_flip($this->ofMonth($siteIds, $month));
        $states = array_filter($this->states($siteIds), static fn (array $s): bool => $only === null || isset($only[$s['id']]));
        $states = array_filter($states, static fn (array $s): bool => $level === 'red' ? $s['red'] > 0 : ($level === 'yellow' ? $s['yellow'] > 0 : $s['red'] + $s['yellow'] > 0));
        if ($kind !== '') {
            $has = $this->rowsOf(array_column($states, 'id'));
            $states = array_filter($states, static fn (array $s): bool => array_filter($has[$s['id']] ?? [], static fn (array $r): bool => $r['kind'] === $kind && $r['level'] !== 'ok' && ($level === '' || $r['level'] === $level)) !== []);
        }
        usort($states, static fn (array $a, array $b): int => [$b['red'], $b['yellow'], $b['id']] <=> [$a['red'], $a['yellow'], $a['id']]);
        $shown = array_slice($states, ($page - 1) * $per, $per);
        $rows = $this->rowsOf(array_column($shown, 'id'));
        $titles = SeoArticle::query()->whereIn('id', array_column($shown, 'id'))->pluck('title', 'id');

        return [
            'items' => array_map(static fn (array $s): array => [
                'article_id' => $s['id'], 'site_id' => $s['site_id'], 'title' => (string) ($titles[$s['id']] ?? ''), 'red' => $s['red'], 'yellow' => $s['yellow'], 'checked_at' => $s['at'], 'changed' => $s['changed'],
                'rows' => array_values(array_filter($rows[$s['id']] ?? [], static fn (array $r): bool => $r['level'] !== 'ok' && ($kind === '' || $r['kind'] === $kind) && ($level === '' || $r['level'] === $level))),
            ], $shown),
            'total' => count($states), 'page' => $page, 'per_page' => $per,
        ];
    }

    /**
     * What the checked articles and the website settings say now, per kind and value. Only for a person to look at: the
     * most frequent value is not the right one because of that.
     *
     * @param  list<int>  $siteIds
     * @param  int  $perSite  sentences kept per value and website, so that one website does not hide the others
     * @return array<string, list<array{value: string, articles: int, samples: list<array<string, mixed>>}>>
     */
    public function seen(array $siteIds, int $perSite = 5, int $samples = 5, int $values = 30): array
    {
        $found = [];
        $add = static function (array $r, array $from) use (&$found, $perSite, $samples): void {
            // “10 năm”, “hơn 10 năm” and “Hơn 10 năm” are one line.
            $key = trim(preg_replace('/^(?:hơn|trên|khoảng|gần|chỉ)\s+/u', '', mb_strtolower($r['value'], 'UTF-8')) ?? '');
            $row = &$found[$r['kind']][$key];
            $row ??= ['value' => $r['value'], 'ids' => [], 'samples' => [], 'of' => []];
            $row['ids'][$from['article_id'] ?? 'site:'.$from['site_id']] = true;
            $of = $r['place'] === 'site' ? 'site' : $from['site_id'];
            if (count($row['samples']) < $samples && ($row['of'][$of] ?? 0) < $perSite) {
                $row['of'][$of] = ($row['of'][$of] ?? 0) + 1;
                $row['samples'][] = $from + ['quote' => $r['quote'], 'place' => $r['place'], 'heading' => $r['heading'], 'message' => $r['message'] ?? ''];
            }
        };
        foreach ($siteIds as $siteId) {
            $site = \App\Models\Site::query()->find($siteId);
            $text = $site === null ? '' : (string) ($this->knowledge->getForSite($site)['short_description'] ?? '');
            foreach (BusinessClaims::find('<p>'.htmlspecialchars('Chúng tôi: '.$text).'</p>') as $c) {
                $add(['place' => 'site', 'heading' => '', 'quote' => preg_replace('/^Chúng tôi: /u', '', $c['quote'])] + $c, ['article_id' => null, 'site_id' => $siteId, 'title' => 'Mô tả website']);
            }
        }
        $states = $this->states($siteIds);
        $rows = $this->rowsOf(array_column($states, 'id'));
        $titles = SeoArticle::query()->whereIn('id', array_keys($rows))->pluck('title', 'id');
        foreach ($states as $s) {
            foreach ($rows[$s['id']] ?? [] as $r) {
                if ($r['kind'] !== 'forbidden') {
                    $add($r, ['article_id' => $s['id'], 'site_id' => $s['site_id'], 'title' => (string) ($titles[$s['id']] ?? '')]);
                }
            }
        }

        return array_map(static function (array $rows) use ($values): array {
            $list = array_map(static fn (array $v): array => ['value' => $v['value'], 'articles' => count($v['ids']), 'samples' => $v['samples']], array_values($rows));
            usort($list, static fn (array $a, array $b): int => $b['articles'] <=> $a['articles']);

            return array_slice($list, 0, $values);
        }, $found);
    }

    /**
     * Articles of the content plan of one month.
     *
     * @param  list<int>  $siteIds
     * @return list<int>
     */
    private function ofMonth(array $siteIds, string $month): array
    {
        return DB::connection(self::C)->table('seo_project_tasks as t')->join('seo_projects as p', 'p.id', '=', 't.project_id')
            ->whereIn('t.site_id', $siteIds)->whereNull('t.deleted_at')->whereNotNull('t.article_id')
            ->whereBetween('p.month', [$month.'-01', \Illuminate\Support\Carbon::parse($month.'-01')->endOfMonth()->format('Y-m-d')])
            ->distinct()->pluck('t.article_id')->map(static fn ($id): int => (int) $id)->all();
    }

    /**
     * @param  list<int>  $siteIds
     * @return list<array{id: int, site_id: int, ref: ?string, red: int, yellow: int, at: string, changed: bool}>
     */
    private function states(array $siteIds): array
    {
        if ($siteIds === []) {
            return [];
        }

        return DB::connection(self::C)->table('article_meta as m')->join('articles as a', 'a.id', '=', 'm.article_id')
            ->whereIn('a.site_id', $siteIds)->whereNull('a.deleted_at')->where('m.meta_key', self::STATE)->orderBy('a.id')
            ->get(['a.id', 'a.site_id', 'a.updated_at', 'm.meta_value'])
            ->map(static function (object $r): array {
                [$ref, $red, $yellow, $at] = explode('|', (string) $r->meta_value) + ['', '0', '0', ''];

                return ['id' => (int) $r->id, 'site_id' => (int) $r->site_id, 'ref' => $ref === '' ? null : $ref, 'red' => (int) $red, 'yellow' => (int) $yellow, 'at' => $at, 'changed' => (string) $r->updated_at > \Illuminate\Support\Carbon::parse($at, 'UTC')->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s')];
            })->all();
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, list<array<string, mixed>>>
     */
    private function rowsOf(array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 500) as $part) {
            foreach (DB::connection(self::C)->table('article_meta')->whereIn('article_id', $part)->where('meta_key', self::ROWS)->pluck('meta_value', 'article_id') as $id => $json) {
                $out[(int) $id] = (array) json_decode((string) $json, true);
            }
        }

        return $out;
    }

    /** @return array{names: list<string>, facts: list<array<string, mixed>>, ref: ?string} */
    private function site(SeoArticle $article): array
    {
        return $this->sites[(int) $article->site_id] ??= (function () use ($article): array {
            $mine = $this->facts->forSite($article->site);
            $company = $article->site === null ? '' : (string) ($this->knowledge->getForSite($article->site)['company_short_identity'] ?? '');

            // The company description can be a whole sentence; only its first part is a name.
            return ['names' => array_values(array_filter([$mine['name'] ?? '', trim(preg_split('/[,.;–(-]/u', $company)[0] ?? '')])), 'facts' => $mine['facts'] ?? [], 'ref' => $mine['ref'] ?? null];
        })();
    }
}
