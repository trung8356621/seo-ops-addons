<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Routing;

/**
 * Skill Retrieval V1.2 research: runtime canonical-English rewriting for routing (CPU only, no model).
 *
 * language(): 'en' (clearly English, rewrite skipped), 'vi' or 'mixed'.
 * canonicalize(): folds the message, maps the longest glossary phrase at each position to its canonical
 * English SEO-OPS term, drops Vietnamese function words and keeps unknown tokens (product names, numbers).
 * Quoted spans ('balo du lịch') are kept verbatim. The result is a routing representation only: the
 * original message still goes to the execution detector, the answer model and Native Agents.
 */
final class QueryCanonicalizer
{
    private const MAX_NGRAM = 5;

    /** Folded tokens that occur in Vietnamese but not in English text. */
    private const VI_MARKERS = ['cua', 'nhung', 'nao', 'cac', 'bai', 'khoa', 'chua', 'khong', 'giup', 'minh', 'xem', 'bao', 'nhieu', 'dang', 'duoc', 'gi',
        'cho', 'toi', 'voi', 'trong', 'theo', 'tu', 'viet', 'diem', 'nhat', 'hien', 'thi', 'lien', 'ket', 'noi', 'chu', 'de', 'nhom', 'dong', 'bo', 'lich', 'su',
        'roi', 'ko', 'dc', 'bv', 'thap', 'cao', 'sao', 'tuan', 'thang', 'nay', 'ngay', 'luot', 'nhap', 'trang', 'thieu', 'trung', 'hong', 'da',
        'co', 'la', 'va', 'cai', 'thien', 'goi', 'y', 'liet', 'ke', 'danh', 'sach', 'tim', 'loc', 'dem', 'tong', 'quan', 'du', 'tien', 'xong', 'mo', 'coi',
        'tro', 'toi', 'uu', 'sua', 'chua', 'nua', 'luon', 'nhe', 'nha', 'di', 'oi', 'vay', 'con', 'ben'];

    /** @param array<string, string> $phrases folded phrase => canonical English @param list<string> $drop folded tokens dropped */
    public function __construct(private readonly array $phrases, private readonly array $drop) {}

    public static function load(string $path): self
    {
        $data = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        $phrases = [];
        foreach ((array) ($data['phrases'] ?? []) as $key => $value) {
            $phrases[trim(InputNormalizer::fold((string) $key))] = (string) $value;
        }

        return new self($phrases, array_map(static fn ($t): string => InputNormalizer::fold((string) $t), (array) ($data['drop'] ?? [])));
    }

    public function language(string $message): string
    {
        // Quoted spans (article / product names) do not decide the language.
        $message = preg_replace('/["\'‘’“”][^"\'‘’“”]{2,80}["\'‘’“”]/u', ' ', $message) ?? $message;
        $lower = mb_strtolower($message);
        $folded = InputNormalizer::fold($message);
        if ($folded !== $lower) {
            return $this->viShare($folded) >= 0.85 ? 'vi' : 'mixed';
        }
        $tokens = $this->tokens($folded);
        $vi = count(array_filter($tokens, fn (string $t): bool => in_array($t, self::VI_MARKERS, true)));

        return $vi === 0 ? 'en' : 'mixed';
    }

    public function canonicalize(string $message): string
    {
        $out = [];
        $parts = preg_split('/(["\'‘’“”][^"\'‘’“”]{2,80}["\'‘’“”])/u', $message, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [$message];
        foreach ($parts as $part) {
            if (preg_match('/^["\'‘’“”].*["\'‘’“”]$/u', $part) === 1) {
                $out[] = trim($part, "\"'‘’“” ");

                continue;
            }
            $tokens = $this->tokens(InputNormalizer::fold($part));
            $count = count($tokens);
            for ($i = 0; $i < $count;) {
                $matched = false;
                for ($n = min(self::MAX_NGRAM, $count - $i); $n >= 1; $n--) {
                    $key = implode(' ', array_slice($tokens, $i, $n));
                    if (isset($this->phrases[$key])) {
                        if ($this->phrases[$key] !== '') {
                            $out[] = $this->phrases[$key];
                        }
                        $i += $n;
                        $matched = true;

                        break;
                    }
                }
                if ($matched) {
                    continue;
                }
                if (! in_array($tokens[$i], $this->drop, true)) {
                    $out[] = $tokens[$i];
                }
                $i++;
            }
        }
        $deduped = [];
        foreach (preg_split('/\s+/u', implode(' ', $out), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if ($deduped === [] || end($deduped) !== $word) {
                $deduped[] = $word;
            }
        }
        $text = implode(' ', $deduped);

        return $text !== '' ? $text : trim(InputNormalizer::fold($message));
    }

    /** @return list<string> */
    private function tokens(string $folded): array
    {
        return preg_split('/[^\p{L}\p{N}\-]+/u', $folded, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private function viShare(string $folded): float
    {
        $tokens = $this->tokens($folded);
        if ($tokens === []) {
            return 0.0;
        }
        $en = count(array_filter($tokens, static fn (string $t): bool => in_array($t, ['seo', 'keyword', 'keywords', 'kw', 'link', 'internal', 'draft', 'publish',
            'meta', 'title', 'page', 'post', 'click', 'top', 'list', 'check', 'project', 'content', 'topic', 'cluster', 'sync', 'status', 'data', 'focus', 'score',
            'traffic', 'site', 'web', 'website', 'google', 'search', 'console', 'gsc', 'wp', 'wordpress', 'orphan', 'broken', 'ctr', 'volume', 'team'], true)));

        return 1 - $en / count($tokens);
    }
}
