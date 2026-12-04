<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\InternalLink\SemanticTag;

use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Omnichannel\Addons\Seo\Support\AnchorPhraseQuality;

/**
 * Task 2A lazy candidate extraction for ONE article (no corpus index, no other article bodies).
 *
 * Sources (provenance kept per candidate):
 * - dictionary  : Keyword of the site found in the article (system_tag when it carries the Vocabulary System Tag)
 * - run         : RAKE-like run of 2–6 tokens (or one token >= 10 chars) between minimal delimiters
 * - keyword     : sub-span validated by the GLOBAL keywords table (boundary evidence only — no keyword_id,
 *                 membership, target URL or other-site data is taken from it)
 * - title_heading: sub-span found in the site's titles / stored headings or this article's own headings/title
 * - recurs      : sub-span that is also a full run elsewhere in this article
 *
 * Headings, captions, shortcodes and boilerplate (URL / e-mail / hotline) are never anchor candidates.
 * Occurrence counts are token-bounded per block over unlinked text, normalized like the Editor JS matcher.
 */
final class ArticleTagCandidateExtractor
{
    /** @var callable(list<string>): array<string, true> */
    private $globalLookup;

    public function __construct(
        private readonly ArticleBlockParser $parser = new ArticleBlockParser(),
        ?callable $globalLookup = null,
    ) {
        $this->globalLookup = $globalLookup ?? [self::class, 'globalKeywordKeys'];
    }

    /**
     * @param  array{titles: list<string>, postings: array<string, list<int>>, light: array<string, true>,
     *     dictionary: array<string, int>, system_tag: array<int, true>}  $evidence
     * @return array{candidates: list<array<string, mixed>>, total: int, truncated: int, blocks: int, tokens: int}
     */
    public function extract(string $html, array $evidence, string $ownTitle = '', ?int $limit = null): array
    {
        $limit ??= max(1, (int) config('semantic_tags.candidate_limit', 300));
        $dfHigh = (float) config('semantic_tags.title_df_high', 0.15);
        $blocks = $this->parser->parse($html);

        $segments = [];           // body token segments (n-grams never cross)
        $unlinkedKeys = [];       // per unlinked chunk key (occurrence counting)
        $unlinkedRaw = [];        // raw text, same order (context)
        $linkedKeys = [];
        $ownLight = [];
        foreach (SemanticTagText::segments($ownTitle) as $segment) {
            foreach (SemanticTagText::runs($segment) as $run) {
                $ownLight[implode(' ', $run)] = true;
            }
        }
        $tokenCount = 0;
        foreach ($blocks as $block) {
            if ($block['heading']) {
                $text = implode(' ', array_map(static fn (array $p): string => $p['text'], $block['pieces']));
                foreach (SemanticTagText::segments($text) as $segment) {
                    foreach (SemanticTagText::runs($segment) as $run) {
                        $ownLight[implode(' ', $run)] = true;
                    }
                }

                continue;
            }
            $chunk = '';
            foreach ($block['pieces'] as $piece) {
                if ($piece['linked']) {
                    $this->pushChunk($chunk, $segments, $unlinkedKeys, $unlinkedRaw, $tokenCount);
                    $chunk = '';
                    $key = SemanticTagText::key($piece['text']);
                    if ($key !== '') {
                        $linkedKeys[] = $key;
                    }

                    continue;
                }
                $chunk .= $piece['text'];
            }
            $this->pushChunk($chunk, $segments, $unlinkedKeys, $unlinkedRaw, $tokenCount);
        }

        // n-gram index (1..8 tokens) for Dictionary matching
        $index = [];
        foreach ($segments as $segment) {
            $n = count($segment);
            for ($k = 1; $k <= 8; $k++) {
                for ($i = 0; $i + $k <= $n; $i++) {
                    $gram = implode(' ', array_slice($segment, $i, $k));
                    $index[$gram] = ($index[$gram] ?? 0) + 1;
                }
            }
        }

        $freq = [];
        $sources = [];
        $dictionary = $evidence['dictionary'] ?? [];
        foreach ($index as $gram => $count) {
            if (isset($dictionary[$gram])) {
                $freq[$gram] = $count;
                $sources[$gram]['dictionary'] = true;
                if (isset($evidence['system_tag'][$dictionary[$gram]])) {
                    $sources[$gram]['system_tag'] = true;
                }
            }
        }

        $runs = [];
        $ownRuns = [];
        foreach ($segments as $segment) {
            foreach (SemanticTagText::runs($segment) as $run) {
                $runs[] = $run;
                $full = implode(' ', $run);
                $ownRuns[$full] = ($ownRuns[$full] ?? 0) + 1;
            }
        }

        $subs = [];
        foreach ($runs as $run) {
            $n = count($run);
            $full = implode(' ', $run);
            if (($n >= 2 && $n <= 6) || ($n === 1 && mb_strlen($full) >= 10)) {
                if (! isset($sources[$full]['dictionary'])) {
                    $freq[$full] = ($freq[$full] ?? 0) + 1;
                }
                $sources[$full]['run'] = true;
            }
            for ($k = 2; $k <= min(6, $n); $k++) {
                for ($i = 0; $i + $k <= $n; $i++) {
                    $sub = implode(' ', array_slice($run, $i, $k));
                    if ($sub !== $full) {
                        $subs[] = $sub;
                    }
                }
            }
        }
        $light = $evidence['light'] ?? [];
        $uniqueSubs = array_values(array_unique($subs));
        $global = $uniqueSubs === [] ? [] : ($this->globalLookup)($uniqueSubs);
        foreach ($subs as $sub) {
            $why = isset($global[$sub]) ? 'keyword'
                : ((isset($light[$sub]) || isset($ownLight[$sub])) ? 'title_heading'
                    : (isset($ownRuns[$sub]) ? 'recurs' : null));
            if ($why === null) {
                continue;
            }
            if (! isset($sources[$sub]['dictionary'])) {
                $freq[$sub] = ($freq[$sub] ?? 0) + 1;
            }
            $sources[$sub][$why] = true;
        }

        $rows = [];
        foreach ($freq as $key => $count) {
            $key = (string) $key;
            if (SemanticTagText::allDigits($key) || in_array($key, AnchorPhraseQuality::GENERIC_ANCHORS, true)) {
                continue;
            }
            $occurrences = 0;
            $contextRaw = null;
            foreach ($unlinkedKeys as $i => $chunkKey) {
                $hits = SemanticTagText::countIn($chunkKey, $key);
                if ($hits > 0) {
                    $occurrences += $hits;
                    $contextRaw ??= $unlinkedRaw[$i];
                }
            }
            $linked = 0;
            foreach ($linkedKeys as $linkedKey) {
                $linked += SemanticTagText::countIn($linkedKey, $key);
            }
            if ($occurrences + $linked === 0) {
                continue;
            }
            $src = $sources[$key] ?? [];
            $keywordId = $dictionary[$key] ?? null;
            if ($keywordId !== null) {
                $src['dictionary'] = true;
                if (isset($evidence['system_tag'][$keywordId])) {
                    $src['system_tag'] = true;
                }
            }
            $titleDf = SemanticTagSiteEvidence::titleDf($evidence, $key);
            $rows[] = [
                'ref' => SemanticTagText::ref($key),
                'key' => $key,
                'phrase' => $key,
                'sources' => array_keys($src),
                'keyword_id' => $keywordId,
                'system_tag' => isset($src['system_tag']),
                'linkable' => $occurrences > 0 && ! AnchorPhraseQuality::isGenericPhrase($key),
                'occurrence_count' => $occurrences,
                'linked_occurrences' => $linked,
                'context' => $contextRaw !== null ? self::context($contextRaw, $key) : '',
                'signals' => [
                    'freq' => (int) $count,
                    'title_df' => round($titleDf, 4),
                    'tokens' => substr_count($key, ' ') + 1,
                ],
            ];
        }

        usort($rows, static function (array $a, array $b) use ($dfHigh): int {
            return self::priority($b, $dfHigh) <=> self::priority($a, $dfHigh) ?: strcmp($a['key'], $b['key']);
        });
        $total = count($rows);

        return [
            'candidates' => array_slice($rows, 0, $limit),
            'total' => $total,
            'truncated' => max(0, $total - $limit),
            'blocks' => count($blocks),
            'tokens' => $tokenCount,
        ];
    }

    /**
     * Body occurrences (headings excluded, block-bounded) for arbitrary phrases, e.g. the user-edited group.
     *
     * @param  list<string>  $phrases
     * @return array<string, array{phrase: string, key: string, occurrence_count: int, linked_occurrences: int, context: string}>
     */
    public function occurrences(string $html, array $phrases): array
    {
        $unlinkedKeys = [];
        $unlinkedRaw = [];
        $linkedKeys = [];
        $segments = [];
        $tokens = 0;
        foreach ($this->parser->parse($html) as $block) {
            if ($block['heading']) {
                continue;
            }
            $chunk = '';
            foreach ($block['pieces'] as $piece) {
                if ($piece['linked']) {
                    $this->pushChunk($chunk, $segments, $unlinkedKeys, $unlinkedRaw, $tokens);
                    $chunk = '';
                    $key = SemanticTagText::key($piece['text']);
                    if ($key !== '') {
                        $linkedKeys[] = $key;
                    }

                    continue;
                }
                $chunk .= $piece['text'];
            }
            $this->pushChunk($chunk, $segments, $unlinkedKeys, $unlinkedRaw, $tokens);
        }

        $out = [];
        foreach ($phrases as $phrase) {
            $key = SemanticTagText::key((string) $phrase);
            if ($key === '' || isset($out[$key])) {
                continue;
            }
            $count = 0;
            $context = null;
            foreach ($unlinkedKeys as $i => $chunkKey) {
                $hits = SemanticTagText::countIn($chunkKey, $key);
                if ($hits > 0) {
                    $count += $hits;
                    $context ??= self::context($unlinkedRaw[$i], $key);
                }
            }
            $linked = 0;
            foreach ($linkedKeys as $linkedKey) {
                $linked += SemanticTagText::countIn($linkedKey, $key);
            }
            $out[$key] = [
                'phrase' => trim((string) preg_replace('/\s+/u', ' ', SemanticTagText::nfc((string) $phrase))),
                'key' => $key,
                'occurrence_count' => $count,
                'linked_occurrences' => $linked,
                'context' => $context ?? '',
            ];
        }

        return $out;
    }

    /**
     * Body anchors (non-heading) whose WHOLE text is one of the phrases — the already-linked occurrences of a
     * group. Consecutive linked pieces with the same href form one anchor (formatting inside <a> is fine).
     * Same rule as the editor's phraseAnchorsInRuns, so server and editor agree on "linked occurrence".
     *
     * @param  list<string>  $phrases
     * @return list<array{phrase: string, key: string, href: string, linked_count: int}>
     */
    public function linkedAnchors(string $html, array $phrases): array
    {
        $wanted = [];
        foreach ($phrases as $phrase) {
            $key = SemanticTagText::key((string) $phrase);
            if ($key !== '' && ! isset($wanted[$key])) {
                $wanted[$key] = trim((string) preg_replace('/\s+/u', ' ', SemanticTagText::nfc((string) $phrase)));
            }
        }
        if ($wanted === []) {
            return [];
        }

        $counts = [];
        $flush = static function (string $text, string $href) use (&$counts, $wanted): void {
            $key = SemanticTagText::key($text);
            if ($href === '' || ! isset($wanted[$key])) {
                return;
            }
            $counts[$key."\0".$href] = ($counts[$key."\0".$href] ?? 0) + 1;
        };
        foreach ($this->parser->parse($html) as $block) {
            if ($block['heading']) {
                continue;
            }
            $text = '';
            $href = null;
            foreach ($block['pieces'] as $piece) {
                if ($piece['linked'] && $href === $piece['href']) {
                    $text .= $piece['text'];

                    continue;
                }
                if ($href !== null) {
                    $flush($text, $href);
                }
                [$text, $href] = $piece['linked'] ? [$piece['text'], $piece['href']] : ['', null];
            }
            if ($href !== null) {
                $flush($text, $href);
            }
        }

        $out = [];
        foreach ($counts as $id => $count) {
            [$key, $href] = explode("\0", $id, 2);
            $out[] = ['phrase' => $wanted[$key], 'key' => $key, 'href' => $href, 'linked_count' => $count];
        }

        return $out;
    }

    /**
     * Benchmark priority (bench3.prio_key): dictionary, validated evidence, recurring, specific, frequency.
     *
     * @param  array<string, mixed>  $row
     * @return list<int|float|bool>
     */
    private static function priority(array $row, float $dfHigh): array
    {
        $src = array_flip($row['sources']);
        $df = (float) $row['signals']['title_df'];

        return [
            isset($src['dictionary']),
            isset($src['keyword']) || isset($src['title_heading']),
            $row['signals']['freq'] >= 2,
            $df < $dfHigh,
            (int) $row['signals']['freq'],
            -$df,
        ];
    }

    /**
     * @param  list<list<string>>  $segments
     * @param  list<string>  $unlinkedKeys
     * @param  list<string>  $unlinkedRaw
     */
    private function pushChunk(string $chunk, array &$segments, array &$unlinkedKeys, array &$unlinkedRaw, int &$tokens): void
    {
        if (trim($chunk) === '') {
            return;
        }
        foreach (SemanticTagText::segments($chunk) as $segment) {
            $segments[] = $segment;
            $tokens += count($segment);
        }
        $key = SemanticTagText::key($chunk);
        if ($key !== '') {
            $unlinkedKeys[] = $key;
            $unlinkedRaw[] = trim((string) preg_replace('/\s+/u', ' ', SemanticTagText::nfc($chunk)));
        }
    }

    public static function context(string $raw, string $key): string
    {
        $width = max(20, (int) config('semantic_tags.context_chars', 120));
        $needle = str_replace(' ', '\W+', preg_quote($key, '/'));
        if (preg_match('/'.$needle.'/iu', $raw, $m, PREG_OFFSET_CAPTURE) === 1) {
            $pos = mb_strlen(substr($raw, 0, (int) $m[0][1]));
            $start = max(0, $pos - intdiv($width, 2));
            $slice = mb_substr($raw, $start, $width);

            return ($start > 0 ? '…' : '').trim($slice).($start + $width < mb_strlen($raw) ? '…' : '');
        }

        return mb_substr($raw, 0, $width);
    }

    /**
     * Global keywords as boundary evidence only. Returns the subset of $keys that exist as a Keyword phrase.
     *
     * @param  list<string>  $keys
     * @return array<string, true>
     */
    public static function globalKeywordKeys(array $keys): array
    {
        $found = [];
        $wanted = array_fill_keys($keys, true);
        foreach (array_chunk($keys, 500) as $chunk) {
            $query = DB::connection('omi_seo_ai')->table('keywords');
            // Keys are lowercase. MySQL utf8mb4_unicode_ci matches stored phrases of any case/accent;
            // PostgreSQL compares exactly, so match on the same identity as the unique index.
            $query->getConnection()->getDriverName() === 'pgsql'
                ? $query->whereRaw('seo_phrase_key(phrase) IN ('.implode(',', array_fill(0, count($chunk), 'seo_phrase_key(?)')).')', $chunk)
                : $query->whereIn('phrase', $chunk);
            $phrases = $query->pluck('phrase');
            foreach ($phrases as $phrase) {
                $key = SemanticTagText::key(Keyword::decodePhrase((string) $phrase));
                if (isset($wanted[$key])) {
                    $found[$key] = true;
                }
            }
        }

        return $found;
    }
}
