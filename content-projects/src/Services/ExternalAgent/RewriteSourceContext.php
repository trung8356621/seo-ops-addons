<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ExternalAgent;

use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCandidatePoolService;
use Omnichannel\Addons\Seo\Services\SeoAnalyzerService;
use Omnichannel\Addons\WordPress\Services\WordPressArticleContentService;
use RuntimeException;

/**
 * What the Agent needs to know about the existing article before it rewrites it: its text (bounded, readable, links
 * inline), SEO metadata, search data and the reason for optimising. Reads what SEO-OPS already stores; a body that is
 * only on WordPress is pulled in exactly as opening the Article Editor does, so it also reaches Version History.
 */
final class RewriteSourceContext
{
    private const C = 'omi_seo_ai';

    /** About three long articles of plain text; everything is sent once per prompt. */
    public const MAX_CONTENT_CHARS = 30000;

    public const MAX_QUERIES = 10;

    private const GSC_DAYS = 90;

    /**
     * @return array<string, mixed>|null null when the item does not rewrite an existing article
     */
    public function build(SeoProjectTask $task, ?SeoArticle $article): ?array
    {
        if (! $article instanceof SeoArticle || ! in_array(SeoProjectTask::normalizeType((string) $task->type), SeoProjectTask::typesRequiringExistingArticle(), true)) {
            return null;
        }
        $article->loadMissing(['site', 'wordpressLink', 'articleMetas', 'seoProfile']);
        $html = $this->html($article);
        $url = $this->url($article);
        $domain = (string) ($article->site instanceof Site ? $article->site->domain : '');
        $keyword = trim((string) ($task->keyword ?: $article->articleMetas->firstWhere('meta_key', 'seo_focus_keyword')?->meta_value));
        $text = self::readable($html, $url);
        $cut = mb_strlen($text) > self::MAX_CONTENT_CHARS;
        $analyzer = app(SeoAnalyzerService::class);

        return [
            'article_id' => (int) $article->id,
            'title' => trim((string) $article->title),
            'url' => $url !== '' ? $url : null,
            'focus_keyword' => $keyword !== '' ? $keyword : null,
            'seo_title' => trim($analyzer->resolveSeoTitleForArticle($article)) ?: null,
            'meta_description' => mb_substr($analyzer->resolveMetaDescriptionForArticle($article), 0, 500) ?: null,
            'content' => $cut ? self::cut($text) : $text,
            'content_truncated' => $cut,
            'unverified_links' => $this->unverifiedLinks($text, $domain, (int) $article->site_id),
            'performance' => $this->performance((int) $article->site_id, $url, $keyword),
            'reason' => mb_substr(trim((string) $task->rewrite_notes), 0, 2000) ?: null,
        ];
    }

    /**
     * The page a new Case Study is written from: its text is the only source of facts.
     *
     * @return array{article_id: int, title: string, url: ?string, content: string}
     */
    public function caseSource(?SeoArticle $article): array
    {
        $text = '';
        if ($article instanceof SeoArticle) {
            $article->loadMissing(['wordpressLink', 'articleMetas']);
            $text = self::readable($this->html($article), $this->url($article));
        }
        if (mb_strlen(preg_replace('/!\[[^\]]*\]\([^)]*\)|\s+/u', '', $text) ?? '') < 120) {
            throw new RuntimeException('CASE_STUDY_SOURCE_MISSING: trang gốc của Case Study không còn hoặc không có nội dung, nên chưa viết. Chọn trang khác hoặc đổi loại nội dung.', 409);
        }

        return ['article_id' => (int) $article->id, 'title' => trim((string) $article->title), 'url' => $this->url($article) ?: null,
            'content' => mb_strlen($text) > self::MAX_CONTENT_CHARS ? self::cut($text) : $text];
    }

    private function url(SeoArticle $article): string
    {
        return trim((string) ($article->wordpressLink?->observed_permalink ?: $article->articleMetas->firstWhere('meta_key', 'wp_permalink')?->meta_value));
    }

    private function html(SeoArticle $article): string
    {
        $html = trim((string) ($article->body ?? ''));
        if ($html !== '' || (int) ($article->wordpressLink?->wp_post_id ?? 0) <= 0) {
            return $html;
        }
        $pulled = app(WordPressArticleContentService::class)->hydrateEditorBodyFromWordPress($article);
        if (! ($pulled['success'] ?? false)) {
            throw new RuntimeException('REWRITE_SOURCE_UNAVAILABLE: chưa đọc được nội dung bài cũ từ WordPress, nên chưa viết lại. Thử lại sau.', 409);
        }

        return trim((string) $pulled['html']);
    }

    /** HTML → light Markdown: headings, lists, table rows, links and images; embeds and markup are left out. */
    public static function readable(string $html, string $selfUrl = ''): string
    {
        $t = preg_replace(['/<!--.*?-->/su', '/<(script|style|noscript|iframe|svg|form)\b[^>]*>.*?<\/\1>/isu', '/\[\/?(?:caption|gallery|embed|vc_|et_pb_|toc)[^\]]*\]/iu'], ' ', $html) ?? $html;
        // An image the Agent puts back with the same address is restored with its original markup when the article is saved.
        $t = preg_replace_callback('/<img\b[^>]*>/iu', static function (array $m): string {
            $attr = static fn (string $name): string => preg_match('/\b'.$name.'\s*=\s*(["\'])(.*?)\1/isu', $m[0], $v) === 1 ? trim(html_entity_decode($v[2], ENT_QUOTES | ENT_HTML5)) : '';
            $src = $attr('src');

            return preg_match('/^https?:\/\/[^\s()]+$/i', $src) === 1 ? "\n\n![".str_replace(['[', ']'], '', $attr('alt')).']('.$src.")\n\n" : ' ';
        }, $t) ?? $t;
        $self = self::linkKey($selfUrl);
        $t = preg_replace_callback('/<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)<\/a>/isu', static function (array $m) use ($self): string {
            $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags($m[3])));
            $href = trim(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5));
            if ($text === '') {
                return ' ';
            }
            // Anchors of this page, and the page linking to itself, are not useful links.
            $keep = preg_match('/^(https?:|\/(?!\/)|tel:|mailto:)/i', $href) === 1 && ($self === '' || self::linkKey($href) !== $self);

            return $keep ? '['.$text.']('.$href.')' : $text;
        }, $t) ?? $t;
        $t = preg_replace_callback('/<h([1-6])\b[^>]*>(.*?)<\/h\1>/isu', static fn (array $m): string => "\n\n".str_repeat('#', (int) $m[1]).' '.trim((string) preg_replace('/\s+/u', ' ', strip_tags($m[2])))."\n\n", $t) ?? $t;
        $t = preg_replace(['/<li\b[^>]*>/iu', '/<\/t[dh]>\s*(?=<t[dh]\b)/iu', '/<(?:br|\/tr|\/li)\b[^>]*>/iu', '/<\/(?:p|div|ul|ol|table|blockquote|figure|section)>/iu'], ["\n- ", ' | ', "\n", "\n\n"], $t) ?? $t;
        $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = preg_replace(['/[^\S\n]+/u', '/ ?\n ?/u', '/^-\s*\n+/mu', '/\n{3,}/u'], [' ', "\n", '- ', "\n\n"], $t) ?? $t;

        return trim($t);
    }

    /** Cuts at a paragraph and still names the sections that follow. */
    private static function cut(string $text): string
    {
        $head = mb_substr($text, 0, self::MAX_CONTENT_CHARS);
        $end = mb_strrpos($head, "\n\n");
        $head = $end !== false && $end > self::MAX_CONTENT_CHARS / 2 ? mb_substr($head, 0, $end) : $head;
        preg_match_all('/^#{1,6} .+$/mu', mb_substr($text, mb_strlen($head)), $m);

        return $head.($m[0] !== [] ? "\n\n".implode("\n", array_slice($m[0], 0, 40)) : '');
    }

    /**
     * Links to this website whose page SEO-OPS does not know: they may be categories, or pages that no longer exist.
     *
     * @return list<string>
     */
    private function unverifiedLinks(string $text, string $domain, int $siteId): array
    {
        $host = self::host('https://'.preg_replace('#^https?://#i', '', $domain));
        preg_match_all('/(?<!!)\[[^\]]*\]\((https?:\/\/[^)\s]+|\/[^)\s]*)\)/u', $text, $m);
        $own = [];
        foreach (array_unique($m[1]) as $href) {
            $abs = str_starts_with($href, '/') ? 'https://'.$host.$href : $href;
            $path = trim((string) parse_url($abs, PHP_URL_PATH), '/');
            if ($host !== '' && self::host($abs) === $host && $path !== '') {
                $own[self::linkKey($abs)] = $href;
            }
        }
        if ($own === []) {
            return [];
        }
        $variants = [];
        foreach (array_keys($own) as $key) {
            foreach (['https://', 'https://www.', 'http://', 'http://www.'] as $scheme) {
                array_push($variants, $scheme.$key, $scheme.$key.'/');
            }
        }
        try {
            $db = DB::connection(self::C);
            $known = $db->table('article_meta')->join('articles', 'articles.id', '=', 'article_meta.article_id')
                ->where('articles.site_id', $siteId)->where('article_meta.meta_key', 'wp_permalink')->whereIn('article_meta.meta_value', $variants)->pluck('article_meta.meta_value')
                ->merge($db->table('wordpress_article_links')->join('articles', 'articles.id', '=', 'wordpress_article_links.article_id')
                    ->where('articles.site_id', $siteId)->whereIn('wordpress_article_links.observed_permalink', $variants)->pluck('wordpress_article_links.observed_permalink'));
        } catch (\Throwable $e) {
            Log::warning('content.rewrite_source.links_failed', ['site_id' => $siteId, 'error' => $e->getMessage()]);

            return array_values($own);
        }
        foreach ($known as $url) {
            unset($own[self::linkKey((string) $url)]);
        }

        return array_values($own);
    }

    /**
     * Search Console of the last 90 days: this page when page rows are collected, otherwise the website's queries
     * closest to the focus keyword (labelled as such: they are not measured for this page).
     *
     * @return array{scope: 'page'|'website_queries', days: int, queries: list<array<string, mixed>>}|null
     */
    private function performance(int $siteId, string $url, string $keyword): ?array
    {
        try {
            if (! Schema::connection(self::C)->hasTable('seo_gsc_daily_metrics')) {
                return null;
            }
            $base = static fn () => DB::connection(self::C)->table('seo_gsc_daily_metrics')->where('site_id', $siteId)
                ->where('metric_date', '>=', now()->subDays(self::GSC_DAYS)->toDateString())
                ->whereNotNull('query')->where('query', '!=', '')->groupBy('query')
                ->selectRaw('query, SUM(impressions) as impressions, SUM(clicks) as clicks, SUM(position * impressions) as pos_weight')
                ->orderByDesc('impressions');
            $rows = $url !== '' ? $base()->whereIn('page', [rtrim($url, '/'), rtrim($url, '/').'/'])->limit(self::MAX_QUERIES)->get() : collect();
            $scope = 'page';
            if ($rows->isEmpty()) {
                $scope = 'website_queries';
                $want = self::tokens($keyword);
                $need = max(2, (int) ceil(count($want) * 0.6));
                $rows = count($want) < 2 ? collect() : $base()->where(static fn ($q) => $q->whereNull('page')->orWhere('page', ''))->limit(5000)->get()
                    ->filter(static fn ($r): bool => count(array_intersect($want, self::tokens((string) $r->query))) >= $need)->take(self::MAX_QUERIES);
            }
        } catch (\Throwable $e) {
            Log::warning('content.rewrite_source.gsc_failed', ['site_id' => $siteId, 'error' => $e->getMessage()]);

            return null;
        }
        $queries = $rows->map(static fn ($r): array => [
            'query' => mb_substr((string) $r->query, 0, 120), 'impressions' => (int) $r->impressions, 'clicks' => (int) $r->clicks,
            'position' => (int) $r->impressions > 0 ? round((float) $r->pos_weight / (int) $r->impressions, 1) : null,
        ])->values()->all();

        return $queries === [] ? null : ['scope' => $scope, 'days' => self::GSC_DAYS, 'queries' => $queries];
    }

    /** @return list<string> */
    private static function tokens(string $text): array
    {
        return array_values(array_unique(array_filter(explode(' ', PlanningCandidatePoolService::fold($text)))));
    }

    private static function host(string $url): string
    {
        return (string) preg_replace('/^www\./', '', mb_strtolower((string) parse_url($url, PHP_URL_HOST)));
    }

    /** host/path without scheme, www, query, fragment and closing slash. */
    private static function linkKey(string $url): string
    {
        $host = self::host($url);

        return $host === '' ? '' : rtrim($host.(string) parse_url($url, PHP_URL_PATH), '/');
    }
}
