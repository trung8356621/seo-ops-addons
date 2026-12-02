<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\InternalLink\SemanticTag;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\Content\Support\ArticleLanguageCode;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularySystemTagService;

/**
 * Per site + language evidence for lazy boundary validation (no corpus, no other article bodies):
 * - site titles (normalized) + token postings for title_df,
 * - title / stored-heading runs ("light" phrase set),
 * - site Dictionary (Keywords of the site) phrase -> keyword_id, with the Vocabulary System Tag subset.
 *
 * Laravel cache only, never DB writes. Key = site + language + data signature (count / max updated_at of
 * articles, headings and site keyword metas), so edits and deletions invalidate it; TTL and size caps bound it.
 */
final class SemanticTagSiteEvidence
{
    private const CONNECTION = 'omi_seo_ai';

    private const VERSION = 'v1';

    /** @var array<string, array<string, mixed>> per-request memo */
    private array $memo = [];

    /**
     * @return array{titles: list<string>, postings: array<string, list<int>>, light: array<string, true>,
     *     dictionary: array<string, int>, system_tag: array<int, true>, signature: string, built_ms: int, cache: string}
     */
    public function forSite(int $siteId, string $language): array
    {
        $language = ArticleLanguageCode::normalizeForStorage($language);
        $signature = $this->signature($siteId);
        $key = 'semantic_tags:evidence:'.self::VERSION.':'.$siteId.':'.$language.':'.$signature;
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $pointer = 'semantic_tags:evidence:'.self::VERSION.':'.$siteId.':'.$language.':current';
        $ttl = max(60, (int) config('semantic_tags.site_cache_ttl_seconds', 21600));

        $cached = Cache::get($key);
        if (is_array($cached) && isset($cached['titles'], $cached['dictionary'])) {
            $cached['cache'] = 'hit';

            return $this->memo[$key] = $cached;
        }

        $previous = Cache::get($pointer);
        if (is_string($previous) && $previous !== $key) {
            Cache::forget($previous); // bounded: one live entry per site + language
        }
        $started = hrtime(true);
        $payload = $this->build($siteId, $language);
        $payload['signature'] = $signature;
        $payload['built_ms'] = (int) round((hrtime(true) - $started) / 1_000_000);
        Cache::put($key, $payload, $ttl);
        Cache::put($pointer, $key, $ttl);
        $payload['cache'] = 'miss';

        return $this->memo[$key] = $payload;
    }

    public function forget(int $siteId, string $language): void
    {
        $language = ArticleLanguageCode::normalizeForStorage($language);
        $pointer = 'semantic_tags:evidence:'.self::VERSION.':'.$siteId.':'.$language.':current';
        $previous = Cache::get($pointer);
        if (is_string($previous)) {
            Cache::forget($previous);
        }
        Cache::forget($pointer);
        $this->memo = [];
    }

    /**
     * Share of site titles containing the phrase key (token-bounded).
     *
     * @param  array{titles: list<string>, postings: array<string, list<int>>}  $evidence
     */
    public static function titleDf(array $evidence, string $key): float
    {
        $n = count($evidence['titles']);
        if ($n === 0 || $key === '') {
            return 0.0;
        }
        $tokens = explode(' ', $key);
        $lists = [];
        foreach ($tokens as $token) {
            $list = $evidence['postings'][$token] ?? null;
            if ($list === null) {
                return 0.0;
            }
            $lists[] = $list;
        }
        usort($lists, static fn (array $a, array $b): int => count($a) <=> count($b));
        $ids = array_flip($lists[0]);
        for ($i = 1, $c = count($lists); $i < $c && $ids !== []; $i++) {
            $ids = array_intersect_key($ids, array_flip($lists[$i]));
        }
        $hits = 0;
        foreach (array_keys($ids) as $id) {
            if (SemanticTagText::countIn($evidence['titles'][$id], $key) > 0) {
                $hits++;
            }
        }

        return $hits / $n;
    }

    private function signature(int $siteId): string
    {
        $db = DB::connection(self::CONNECTION);
        $articles = $db->table('articles')->where('site_id', $siteId)
            ->selectRaw('count(*) as c, max(updated_at) as u')->first();
        $headings = $db->table('seo_article_headings as h')
            ->join('articles as a', 'a.id', '=', 'h.article_id')
            ->where('a.site_id', $siteId)
            ->selectRaw('count(*) as c, max(h.updated_at) as u, max(h.id) as m')->first();
        $metas = $db->table('keyword_meta')->where('meta_key', 'like', "site.{$siteId}.%")
            ->selectRaw('count(*) as c, max(id) as m, max(updated_at) as u')->first();
        $siteKeywords = $db->getSchemaBuilder()->hasTable('seo_site_keywords')
            ? $db->table('seo_site_keywords')->where('site_id', $siteId)->selectRaw('count(*) as c, max(updated_at) as u')->first()
            : null;

        return substr(sha1(json_encode([$articles, $headings, $metas, $siteKeywords]) ?: ''), 0, 16);
    }

    /**
     * @return array{titles: list<string>, postings: array<string, list<int>>, light: array<string, true>,
     *     dictionary: array<string, int>, system_tag: array<int, true>}
     */
    private function build(int $siteId, string $language): array
    {
        $db = DB::connection(self::CONNECTION);
        $maxTitles = max(1, (int) config('semantic_tags.site_cache_max_titles', 20000));
        $maxPhrases = max(1, (int) config('semantic_tags.site_cache_max_phrases', 60000));
        $maxDict = max(1, (int) config('semantic_tags.site_cache_max_dictionary', 30000));

        $titles = [];
        $postings = [];
        $light = [];
        $articleIds = [];
        $rows = $db->table('articles')->where('site_id', $siteId)->whereNull('deleted_at')
            ->whereNotNull('title')->where('title', '!=', '')
            ->orderByDesc('id')->limit($maxTitles * 2)
            ->get(['id', 'title', 'language']);
        foreach ($rows as $row) {
            if (count($titles) >= $maxTitles) {
                break;
            }
            if (ArticleLanguageCode::normalizeForStorage((string) ($row->language ?? '')) !== $language) {
                continue;
            }
            $articleIds[] = (int) $row->id;
            $key = SemanticTagText::key((string) $row->title);
            if ($key === '') {
                continue;
            }
            $index = count($titles);
            $titles[] = $key;
            foreach (array_unique(explode(' ', $key)) as $token) {
                $postings[$token][] = $index;
            }
            $this->addRuns($light, (string) $row->title, $maxPhrases);
        }

        foreach (array_chunk($articleIds, 1000) as $chunk) {
            if (count($light) >= $maxPhrases) {
                break;
            }
            $headings = $db->table('seo_article_headings')->whereIn('article_id', $chunk)->pluck('heading_text');
            foreach ($headings as $heading) {
                $this->addRuns($light, (string) $heading, $maxPhrases);
            }
        }

        $systemTagKey = app(VocabularySystemTagService::class)->metaKey($siteId);
        $keywordIds = $db->table('keyword_meta')
            ->where('meta_key', 'like', "site.{$siteId}.%")
            ->distinct()->limit($maxDict)->pluck('keyword_id')->map(static fn ($id): int => (int) $id)->all();
        if ($db->getSchemaBuilder()->hasTable('seo_site_keywords')) {
            $keywordIds = array_merge($keywordIds, $db->table('seo_site_keywords')->where('site_id', $siteId)
                ->limit($maxDict)->pluck('keyword_id')->map(static fn ($id): int => (int) $id)->all());
        }
        $keywordIds = array_slice(array_values(array_unique($keywordIds)), 0, $maxDict);
        $systemTag = [];
        foreach (array_chunk($keywordIds, 1000) as $chunk) {
            foreach ($db->table('keyword_meta')->where('meta_key', $systemTagKey)->whereIn('keyword_id', $chunk)
                ->whereNotNull('meta_value')->where('meta_value', '!=', '')->pluck('keyword_id') as $id) {
                $systemTag[(int) $id] = true;
            }
        }
        $dictionary = [];
        foreach (array_chunk($keywordIds, 1000) as $chunk) {
            foreach ($db->table('keywords')->whereIn('id', $chunk)->get(['id', 'phrase']) as $row) {
                $key = SemanticTagText::key(Keyword::decodePhrase((string) $row->phrase));
                if ($key === '' || mb_strlen($key) > 120) {
                    continue;
                }
                // Prefer the System Tag keyword when two keywords normalize to the same key.
                if (! isset($dictionary[$key]) || isset($systemTag[(int) $row->id])) {
                    $dictionary[$key] = (int) $row->id;
                }
            }
        }

        return [
            'titles' => $titles,
            'postings' => $postings,
            'light' => $light,
            'dictionary' => $dictionary,
            'system_tag' => $systemTag,
        ];
    }

    /**
     * @param  array<string, true>  $light
     */
    private function addRuns(array &$light, string $text, int $max): void
    {
        foreach (SemanticTagText::segments($text) as $segment) {
            foreach (SemanticTagText::runs($segment) as $run) {
                if (count($light) >= $max) {
                    return;
                }
                $n = count($run);
                if ($n >= 1 && $n <= 8) {
                    $light[implode(' ', $run)] = true;
                }
            }
        }
    }
}
