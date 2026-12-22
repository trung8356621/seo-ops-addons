<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use Omnichannel\Addons\SearchIntelligence\Support\KeywordIntelligence\KeywordNormalizer;

/**
 * Analysis copy of a Keyword: joined words split, a cut first letter restored, known spelling slips and accents
 * resolved. The stored Keyword and its URL are never changed; every repair is listed so it can be checked.
 *
 * Works from the shape of a Vietnamese syllable and from the website's own vocabulary (Topics, Tags, Industry Match,
 * other Keywords), so it holds for any website and any later run. A repair with two equally good readings is not
 * guessed: the text is reported as unresolved.
 */
final class KeywordTextRepair
{
    /** A word this frequent on the website is taken as correctly written. */
    private const COMMON = 3;

    private const ONSET = '(?:ngh|ng|nh|gh|gi|kh|ph|th|tr|ch|qu|[bcdđghklmnpqrstvx])?';

    /** Rimes of Vietnamese without tone marks (vowel quality kept). */
    private const RIME = '(?:iêu|yêu|ươu|ươi|uôi|oai|oay|oeo|uây|uya|uyu|iêc|iêm|iên|iêng|iêp|iêt|yêm|yên|yêng|yêt|uôc|uôm|uôn|uông|uôt|ươc|ươm|ươn|ương|ươp|ươt'
        .'|oach|oanh|oang|oăng|oăn|oăt|oac|oam|oan|oat|uyên|uyêt|uynh|uych|uyt|uât|uân|uâng|uêch|uênh|oen|oet|oong'
        .'|ach|anh|ang|ăng|âng|ênh|êch|inh|ich|ong|ông|ung|ưng|eng|ac|am|an|ap|at|ăc|ăm|ăn|ăp|ăt|âc|âm|ân|âp|ât|ec|em|en|ep|et|êm|ên|êp|êt|im|in|ip|it'
        .'|oc|om|on|op|ot|ôc|ôm|ôn|ôp|ôt|ơm|ơn|ơp|ơt|uc|um|un|up|ut|ưc|ưt|ưm|ưn|ai|ao|au|ay|âu|ây|eo|êu|ia|iu|oa|oe|oi|ôi|ơi|ua|uê|ui|uơ|uy|ưa|ưi|ưu'
        .'|a|ă|â|e|ê|i|o|ô|ơ|u|ư|y)';

    /** @var array<string, int> */
    private array $words;

    /** @var array<string, int> */
    private array $pairs = [];

    /** @var array<string, true> words named by a Topic, a Tag or the Industry Context */
    private array $trusted = [];

    /** @var array<string, array<string, true>> folded word => written words */
    private array $wordsByFold = [];

    /** @var array<string, array<string, true>> folded phrase => written phrases */
    private array $byFold = [];

    private KeywordNormalizer $normalizer;

    /**
     * @param  iterable<string>  $corpus  Keywords and page titles of the website
     * @param  iterable<string>  $trusted  Topic names, Tag labels, Industry Match names and aliases
     */
    public function __construct(iterable $corpus, iterable $trusted)
    {
        $this->normalizer = new KeywordNormalizer;
        $this->words = [];
        foreach ([[$corpus, false], [$trusted, true]] as [$phrases, $isTrusted]) {
            foreach ($phrases as $phrase) {
                $t = self::tokens($this->normalizer->normalize((string) $phrase)['normalized_text']);
                foreach ($t as $i => $w) {
                    $this->words[$w] = ($this->words[$w] ?? 0) + 1;
                    $this->wordsByFold[$this->normalizer->fold($w)][$w] = true;
                    if ($isTrusted) {
                        $this->trusted[$w] = true;
                    }
                    if (isset($t[$i + 1])) {
                        $this->pairs[$w.' '.$t[$i + 1]] = ($this->pairs[$w.' '.$t[$i + 1]] ?? 0) + 1;
                    }
                }
                if (count($t) > 1) {
                    $text = implode(' ', $t);
                    $this->byFold[$this->normalizer->fold($text)][$text] = true;
                }
            }
        }
    }

    /**
     * @return array{text: string, tokens: list<string>, repairs: list<array{type: string, from: string, to: string}>, unresolved: list<string>}
     */
    public function repair(string $raw): array
    {
        $repairs = [];
        $unresolved = [];
        $clean = $this->normalizer->normalize($raw)['raw_text'];
        // "khóa kéoYKK": a finished Vietnamese word directly followed by a capital. Product names such as iPad stay.
        $split = (string) preg_replace_callback('/(?<![\p{L}\p{N}])(\p{L}*\p{Ll})(\p{Lu}[\p{L}\p{N}]*)/u', function (array $m) use (&$repairs): string {
            $left = mb_strtolower($m[1]);
            if (isset($this->trusted[mb_strtolower($m[0])]) || mb_strlen($left) < 2 || ! ($this->known($left) || self::accented($left)) || ! (self::isSyllable($left) || isset($this->trusted[$left]))) {
                return $m[0];
            }
            $repairs[] = ['type' => 'joined', 'from' => $m[0], 'to' => $m[1].' '.$m[2]];

            return $m[1].' '.$m[2];
        }, $clean);
        $names = self::names($split);
        $out = [];
        foreach (self::tokens($this->normalizer->normalize($split)['normalized_text']) as $w) {
            if (isset($this->trusted[$w]) || $this->isWritten($w) || preg_match('/\d/', $w) === 1) {
                $out[] = $w;

                continue;
            }
            [$parts, $ambiguous] = $this->splitJoined($w);
            if ($parts !== null) {
                $repairs[] = ['type' => 'joined', 'from' => $w, 'to' => implode(' ', $parts)];
                array_push($out, ...$parts);

                continue;
            }
            if ($ambiguous) {
                $unresolved[] = $w;
            }
            $fixed = isset($names[$w]) ? null : $this->spelling($w);
            if ($fixed !== null) {
                $repairs[] = ['type' => 'spelling', 'from' => $w, 'to' => $fixed];
            }
            $out[] = $fixed ?? $w;
        }
        if (($head = $this->cutHead($out)) !== null) {
            $repairs[] = ['type' => 'cut', 'from' => $out[0], 'to' => $head];
            $out[0] = $head;
        }
        $text = implode(' ', $out);
        if (count($out) > 1 && ! self::accented($text) && $this->unusual($out)) {
            $written = array_values(array_filter(array_keys($this->byFold[$text] ?? []), static fn (string $p): bool => self::accented($p)));
            $accented = count($written) === 1 ? $written[0] : $this->accents($out);
            if ($accented !== null) {
                $repairs[] = ['type' => 'accent', 'from' => $text, 'to' => $accented];
                $text = $accented;
                $out = explode(' ', $text);
            }
        }

        return ['text' => $text, 'tokens' => $out, 'repairs' => $repairs, 'unresolved' => $unresolved];
    }

    /** Some pair of neighbouring words is written this way nowhere else on the website. */
    private function unusual(array $tokens): bool
    {
        foreach ($tokens as $i => $w) {
            if (isset($tokens[$i + 1]) && ($this->pairs[$w.' '.$tokens[$i + 1]] ?? 0) <= 1) {
                return true;
            }
        }

        return false;
    }

    /** Accents for a phrase typed without them, only when the website writes every pair of its words that way. */
    private function accents(array $tokens): ?string
    {
        $read = $this->fromSlug(implode('-', $tokens));
        foreach ($read as $i => $w) {
            if (isset($read[$i + 1]) && ($this->pairs[$w.' '.$read[$i + 1]] ?? 0) < 2) {
                return null;
            }
        }
        $text = implode(' ', $read);

        return self::accented($text) ? $text : null;
    }

    /** Words of a URL slug with the accents the website uses for them, read word after word. @return list<string> */
    public function fromSlug(string $slug): array
    {
        $out = [];
        foreach (self::tokens(str_replace(['-', '_'], ' ', $slug)) as $w) {
            $prev = $out === [] ? null : end($out);
            $best = $w;
            $top = 0;
            foreach (array_keys($this->wordsByFold[$w] ?? []) as $c) {
                $c = (string) $c;
                $score = ($prev === null ? 0 : ($this->pairs[$prev.' '.$c] ?? 0) * 1000) + ($this->words[$c] ?? 0);
                if ($score > $top) {
                    [$top, $best] = [$score, $c];
                }
            }
            $out[] = $best;
        }

        return $out;
    }

    /** The text itself was damaged (joined or cut), not only written without accents. */
    public static function isDamaged(array $repair): bool
    {
        return $repair['unresolved'] !== [] || array_intersect(array_column($repair['repairs'], 'type'), ['joined', 'cut']) !== [];
    }

    /** @return list<string> */
    public static function tokens(string $normalized): array
    {
        $t = (string) preg_replace('/\bba[\s-]+l[ôo]\b/u', 'balo', mb_strtolower($normalized));

        return preg_split('/[^\p{L}\p{N}]+/u', $t, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    public static function isSyllable(string $w): bool
    {
        if (! class_exists(\Normalizer::class)) {
            return false;
        }
        // Drop the tone marks only (grave, acute, tilde, hook above, dot below); ă â ê ô ơ ư đ stay.
        $d = (string) preg_replace('/[\x{0300}\x{0301}\x{0303}\x{0309}\x{0323}]/u', '', (string) \Normalizer::normalize(mb_strtolower($w), \Normalizer::FORM_D));

        return preg_match('/^'.self::ONSET.self::RIME.'$/u', (string) \Normalizer::normalize($d, \Normalizer::FORM_C)) === 1;
    }

    private static function accented(string $w): bool
    {
        return preg_match('/[^\x00-\x7F]/', $w) === 1;
    }

    private function known(string $w): bool
    {
        return isset($this->trusted[$w]) || ($this->words[$w] ?? 0) >= self::COMMON;
    }

    /** A single word, not two: a syllable, or a foreign word the website uses again and again. */
    private function isWritten(string $w): bool
    {
        return self::isSyllable($w) || ($this->words[$w] ?? 0) >= self::COMMON;
    }

    /** @return array{0: list<string>|null, 1: bool} parts, and whether two readings were equally good */
    private function splitJoined(string $w): array
    {
        $best = [];
        $top = 0;
        $len = mb_strlen($w);
        $plain = ! self::accented($w);
        for ($i = 2; $i <= $len - 2; $i++) {
            $parts = [mb_substr($w, 0, $i), mb_substr($w, $i)];
            $score = array_map(fn (string $p): int => $this->known($p) ? 2 : (self::isSyllable($p) && self::accented($p) ? 1 : 0), $parts);
            // Without accents both halves must be words of this website; otherwise a brand name would be cut in two.
            if ($plain ? min($score) < 2 : (max($score) < 2 && min($score) < 1)) {
                continue;
            }
            if (min($score) === 0 && ! self::accented($parts[array_search(max($score), $score, true)])) {
                continue;
            }
            $sum = array_sum($score);
            if ($sum > $top) {
                [$top, $best] = [$sum, [$parts]];
            } elseif ($sum === $top) {
                $best[] = $parts;
            }
        }

        return [count($best) === 1 ? $best[0] : null, count($best) > 1];
    }

    /** One wrong letter in a word of the website's own vocabulary, with a single possible correction. */
    private function spelling(string $w): ?string
    {
        if (mb_strlen($w) < 4 || ($this->words[$w] ?? 0) > 1) {
            return null;
        }
        $hits = [];
        foreach (array_keys($this->trusted) as $t) {
            $t = (string) $t;
            if (mb_strlen($t) >= 4 && ! self::isSyllable($t) && mb_substr($t, 0, 1) === mb_substr($w, 0, 1) && abs(mb_strlen($t) - mb_strlen($w)) <= 1
                && $this->normalizer->fold($t) !== $this->normalizer->fold($w)
                && levenshtein($this->normalizer->fold($t), $this->normalizer->fold($w)) === 1) {
                $hits[$t] = true;
            }
        }

        return count($hits) === 1 ? (string) array_key_first($hits) : null;
    }

    /** "ay balo …" → "may balo …": the first letter was lost while copying. */
    private function cutHead(array $tokens): ?string
    {
        if (count($tokens) < 2 || mb_strlen($tokens[0]) > 6 || $this->known($tokens[0]) || ($this->pairs[$tokens[0].' '.$tokens[1]] ?? 0) > 1) {
            return null;
        }
        $hits = [];
        foreach (array_keys($this->words) as $w) {
            $w = (string) $w;
            if (mb_strlen($w) === mb_strlen($tokens[0]) + 1 && mb_substr($w, 1) === $tokens[0] && ($this->pairs[$w.' '.$tokens[1]] ?? 0) >= self::COMMON) {
                $hits[] = $w;
            }
        }

        return count($hits) === 1 ? $hits[0] : null;
    }

    /** @return array<string, true> words written in capitals inside a mixed-case phrase: names, never corrected */
    private static function names(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $upper = array_filter($words, static fn (string $w): bool => mb_strlen($w) > 1 && mb_strtoupper($w) === $w);

        return count($upper) === count($words) ? [] : array_fill_keys(array_map('mb_strtolower', $upper), true);
    }
}
