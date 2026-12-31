<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Keywords;

use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCandidatePoolService;
use Omnichannel\Addons\ContentProjects\Services\Planning\VietnamesePhrase;

/**
 * Which topic of the website's strategy in effect a keyword belongs to, and what says so (no database, no AI).
 *
 * Four things stay apart here: the knowledge group of the industry (what the Agent said the keyword is about), the
 * website Topic (how existing content is sorted, never read here), the approved strategy topic (the answer), and the
 * keyword. A shared knowledge group alone only narrows the choice down: it is reported, never turned into a link.
 *
 * The link is worked out when it is read, from the strategy in effect. Nothing has to be rewritten when a topic changes,
 * is paused, or moves to another website.
 */
final class KeywordTopicLinker
{
    /** Strongest first. "group" is not a link. */
    public const BASES = ['stored', 'suggested_keyword', 'topic_name', 'canonical_tag', 'topic_content', 'several_topics', 'core_topic', 'group'];

    /**
     * Folded words that fit any topic of this industry ("chất liệu", "kỹ thuật", "trung tâm", "túi vải"): a run made only
     * of these ties nothing together. A material, a product or an occasion has a word of its own ("canvas", "quà tặng").
     */
    private const COMMON_WORDS = [
        'vai', 'chat', 'lieu', 'vat', 'nguyen', 'phu', 'ky', 'thuat', 'cau', 'tao', 'kich', 'thuoc', 'thiet', 'ke', 'cong', 'nghe', 'trung', 'tam', 'hinh', 'anh', 'mau', 'sac', 'size', 'thong', 'so', 'dac', 'diem', 'tinh', 'chi', 'phi',
        'su', 'dung', 'cach', 'huong', 'dan', 'chon', 'lua', 'nhom', 'khach', 'hang', 'nhu', 'sanh', 'bai', 'viet', 'noi', 'tin', 'yeu', 'to', 'dia', 'nguoi', 'mua', 'ban', 'don', 'vi', 'thuc', 'te', 'cung', 'co', 'khong', 'la', 'gi', 'nao',
        've', 'tu', 'den', 'voi', 'khi', 'hoac', 'cua', 'duoc', 'mot', 'nhieu', 'trong', 'tren', 'dang', 'nhat', 'nen', 'nhung', 'kieu', 'dep', 'moi', 'lon', 'nho', 'it', 'phuong', 'an', 'giai', 'phap', 'kinh', 'nghiem', 'tot', 'pho', 'bien',
        'hien', 'nay', 'the', 'ra', 'len', 'nha', 'tung', 'bo', 'du', 'thu', 'mat', 'giup', 'gom', 'ket', 'bi', 'tiet', 'danh', 'sach', 'gioi', 'han', 'tim', 'hieu', 'muc', 'dich', 'phan', 'biet', 'viec', 'khac', 'giu', 'deo', 'doc', 'sap',
        'xep', 'dinh', 'dieu', 'can', 'luu', 'y', 'tieu', 'quyet', 'tong', 'tay', 'qua', 'he', 'giai', 'thich', 'luong', 'am', 'toan', 'dien', 'chung', 'phong', 'uoc', 'lam', 'hai', 'ba', 'giua', 'day', 'dai', 'van', 'hoa', 'nhanh', 'chinh', 'rieng',
    ];

    /** Different names of one thing in this industry, folded: vải bố is canvas, a non-woven bag is "không dệt". */
    private const SYNONYMS = [
        ' ba lo ' => ' balo ', ' vai bo ' => ' vai canvas ', ' non woven ' => ' khong det ', ' nonwoven ' => ' khong det ', ' giu lanh ' => ' giu nhiet ', ' bao bi ' => ' baobi ',
    ];

    /** @var array<string, array{name: string, nodes: list<string>, hints: list<list<string>>, name_text: string, content: string}> */
    private array $topics = [];

    /** What other websites have a topic about: mentioning it in a description does not make it this website's subject. */
    private string $elsewhere;

    /** @var list<string> main subjects of the strategy that belong to no single topic */
    private array $core = [];

    /**
     * @param  list<array<string, mixed>>  $directions  topics of a strategy body; only those in use count
     * @param  list<string>  $coreTopics
     * @param  list<string>  $elsewhere  names of the topics of the other websites of the cluster
     */
    public function __construct(array $directions, array $coreTopics = [], array $elsewhere = [])
    {
        $this->elsewhere = self::sentences($elsewhere);
        foreach ($coreTopics as $t) {
            $words = self::words((string) $t);
            if (count($words) >= 2) {
                $this->core[] = implode(' ', $words);
            }
        }
        foreach ($directions as $d) {
            if (! is_array($d) || ! is_string($d['id'] ?? null) || ($d['status'] ?? 'active') !== 'active') {
                continue;
            }
            $hints = [];
            foreach ((array) ($d['keywords_hint'] ?? []) as $h) {
                $words = self::words((string) $h);
                if (count($words) >= 2) {
                    $hints[] = $words;
                }
            }
            $texts = array_merge([(string) ($d['focus'] ?? ''), (string) ($d['goal'] ?? '')], array_map('strval', (array) ($d['content_ideas'] ?? [])), array_map('strval', (array) ($d['keywords_hint'] ?? [])), self::ownScope((string) ($d['content_scope'] ?? '')));
            $this->topics[$d['id']] = [
                'name' => (string) ($d['name'] ?? $d['id']),
                'nodes' => array_values(array_map('strval', (array) ($d['skill_node_ids'] ?? []))),
                'hints' => $hints,
                'name_text' => self::sentences([(string) ($d['name'] ?? '')]),
                'content' => self::sentences($texts),
            ];
        }
    }

    /**
     * @param  array{phrase: string, node?: ?string, tags?: list<string>, stored?: list<string>}  $keyword
     * @return array{topic_id: ?string, topic_name: ?string, basis: ?string, match: ?string, candidates: list<string>}
     */
    public function link(array $keyword): array
    {
        $none = ['topic_id' => null, 'topic_name' => null, 'basis' => null, 'match' => null, 'candidates' => []];
        foreach ($keyword['stored'] ?? [] as $id) {
            if (isset($this->topics[$id])) {
                return $this->found($id, 'stored', null);
            }
        }
        $node = $keyword['node'] ?? null;
        $phrase = self::words($keyword['phrase']);
        $tags = array_map(static fn (string $t): array => self::words($t), $keyword['tags'] ?? []);
        $best = [];
        foreach ($this->topics as $id => $t) {
            $inGroup = $node !== null && in_array($node, $t['nodes'], true);
            $score = null;
            foreach ($t['hints'] as $hint) {
                if (self::holdsHint($phrase, $hint)) {
                    $score = self::better($score, [4, count($hint), 'suggested_keyword', implode(' ', $hint)]);
                }
            }
            $run = self::sharedRun($phrase, $t['name_text']);
            if ($run !== null) {
                $score = self::better($score, [3, count($run), 'topic_name', implode(' ', $run)]);
            }
            foreach ($tags as $tag) {
                // A tag is a wider word than the keyword: it counts when it is the suggested keyword itself, or when the
                // topic is named after it and the Agent put the keyword in one of its groups.
                if (self::specific($tag) && (in_array($tag, $t['hints'], true) || ($inGroup && str_contains($t['name_text'], ' '.implode(' ', $tag).' ')))) {
                    $score = self::better($score, [2, count($tag), 'canonical_tag', implode(' ', $tag)]);
                }
            }
            // The description of a topic is long: words shared with it count only when the Agent's group agrees.
            if ($inGroup && ($run = self::sharedRun($phrase, $t['content'], $this->elsewhere)) !== null) {
                $score = self::better($score, [1, count($run), 'topic_content', implode(' ', $run)]);
            }
            if ($score !== null) {
                $best[$id] = $score + [4 => $inGroup ? 1 : 0];
            }
        }
        if ($best === []) {
            foreach ($this->core as $core) {
                if (str_contains(' '.implode(' ', $phrase).' ', ' '.$core.' ')) {
                    return ['basis' => 'core_topic', 'match' => $core] + $none;
                }
            }
            $group = $node === null ? [] : array_keys(array_filter($this->topics, static fn (array $t): bool => in_array($node, $t['nodes'], true)));

            return $group === [] ? $none : ['basis' => 'group', 'candidates' => $group] + $none;
        }
        $rank = static fn (array $s): array => [$s[0], $s[1], $s[4]];
        uasort($best, static fn (array $a, array $b): int => $rank($b) <=> $rank($a));
        $ids = array_keys($best);
        $top = $best[$ids[0]];
        $same = array_keys(array_filter($best, static fn (array $s): bool => $rank($s) === $rank($top)));
        if (count($same) > 1) {
            // It belongs to the strategy, but nothing says to which of these topics: a person or the Agent decides.
            return ['basis' => 'several_topics', 'match' => $top[3], 'candidates' => $same] + $none;
        }

        return $this->found($ids[0], $top[2], $top[3]);
    }

    /** @return array<string, string> topic id => name, in the order of the strategy */
    public function names(): array
    {
        return array_map(static fn (array $t): string => $t['name'], $this->topics);
    }

    /** True when at least one topic in use covers this knowledge group. */
    public function coversGroup(?string $node): bool
    {
        foreach ($node === null ? [] : $this->topics as $t) {
            if (in_array($node, $t['nodes'], true)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{topic_id: ?string, topic_name: ?string, basis: ?string, match: ?string, candidates: list<string>} */
    private function found(string $id, string $basis, ?string $match): array
    {
        return ['topic_id' => $id, 'topic_name' => $this->topics[$id]['name'], 'basis' => $basis, 'match' => $match, 'candidates' => []];
    }

    /** @param ?array<int, mixed> $a @param array<int, mixed> $b @return array<int, mixed> */
    private static function better(?array $a, array $b): array
    {
        return $a === null || [$b[0], $b[1]] > [$a[0], $a[1]] ? $b : $a;
    }

    /**
     * The longest run of two or more words of the phrase that the text holds in the same order, one of them specific.
     *
     * @param  list<string>  $words
     * @return ?list<string>
     */
    private static function sharedRun(array $words, string $text, string $except = ''): ?array
    {
        for ($n = count($words), $len = $n; $len >= 2; $len--) {
            for ($i = 0; $i + $len <= $n; $i++) {
                $run = array_slice($words, $i, $len);
                $line = ' '.implode(' ', $run).' ';
                if (str_contains($text, $line) && ! str_contains($except, $line) && self::specific($run)) {
                    return $run;
                }
            }
        }

        return null;
    }

    /** @param list<string> $words */
    private static function specific(array $words): bool
    {
        static $known = []; // a few thousand different words in a whole inventory
        if (count($words) < 2) {
            return false;
        }
        foreach ($words as $w) {
            if (! isset($known[$w])) {
                $folded = PlanningCandidatePoolService::fold($w); // a word whose marks were kept ("tài") is as common as without
                $known[$w] = ! in_array($folded, PlanningCandidatePoolService::GENERIC_WORDS, true) && ! in_array($folded, self::COMMON_WORDS, true) && preg_match('/^\d+$/', $folded) !== 1;
            }
            if ($known[$w]) {
                return true;
            }
        }

        return false;
    }

    /**
     * A suggested keyword is held when all its words are there; one of general words only ("may balo") has to be there as
     * it is written, or every phrase of the industry would hold it.
     *
     * @param  list<string>  $phrase
     * @param  list<string>  $hint
     */
    private static function holdsHint(array $phrase, array $hint): bool
    {
        return self::specific($hint) ? array_diff($hint, $phrase) === [] : str_contains(' '.implode(' ', $phrase).' ', ' '.implode(' ', $hint).' ');
    }

    /**
     * What a topic says it writes about, without the parts that hand a subject to another website.
     *
     * @return list<string>
     */
    private static function ownScope(string $scope): array
    {
        return array_values(array_filter(preg_split('/[.;\n•](?=\s|$)/u', $scope) ?: [], static fn (string $s): bool => preg_match(
            '/(\bkhông (lấn|giành|cạnh tranh|viết|mở rộng|đi sâu|bao gồm|trùng|làm|nhận|tập trung|thay)|tránh|nhường|loại trừ|\.(com|net|vn)\b)/u', mb_strtolower($s)) !== 1));
    }

    /** @param list<string> $texts one searchable line; "|" keeps two sentences apart */
    private static function sentences(array $texts): string
    {
        $out = ' ';
        foreach ($texts as $text) {
            foreach (preg_split('/[^\p{L}\p{M}\p{N}\s\/&-]+/u', $text) ?: [] as $part) {
                $words = self::words($part);
                if ($words !== []) {
                    $out .= implode(' ', $words).' | ';
                }
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        $text = strtr(' '.VietnamesePhrase::text($text).' ', self::SYNONYMS);

        return array_values(array_filter(explode(' ', $text), static fn (string $w): bool => $w !== ''));
    }
}
