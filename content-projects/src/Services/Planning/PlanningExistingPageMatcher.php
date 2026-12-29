<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

/**
 * Compares a keyword for a new article with the pages a website already has (no database, no AI).
 *
 *  - block: the same keyword, or the same search beyond doubt, on a live page;
 *  - warn:  probably the same search, a product page, or an unfinished draft: a person decides;
 *  - null:  the same subject at most. A shared Topic is never evidence here.
 */
final class PlanningExistingPageMatcher
{
    public const BLOCK = 'block';

    public const WARN = 'warn';

    private const LIVE = ['publish', 'published', 'scheduled', 'future'];

    /** Words a title may add to its focus keyword before it is an article with an angle of its own. */
    private const SAME_ANGLE = 2;

    /** Archive pages of the blog list articles: one never blocks, a person decides. */
    private const ARCHIVES = ['post_tag', 'category'];

    /** Words that change what the reader wants; a page and a phrase must agree on them. */
    private const QUESTION = '/ (la gi|ly do|the nao|nhu the nao|tai sao|vi sao|co nen|loi ich|cong dung|cong dụng|uu diem|nhuoc diem|luu y|chu y|dieu can|dieu ban|so sanh|phan biet|danh gia|cac loai vai|xu huong|bi quyet|tieu chi|giai ma|vai tro|y nghia) /';

    /** Districts of the city the workshops name in a title. */
    private const DISTRICT = '/ (quan \d+|binh tan|binh thanh|tan phu|tan binh|go vap|phu nhuan|thu duc|hoc mon|cu chi|nha be|binh chanh) /';

    /** @var array<string, list<int>> */
    private array $titles = [];

    /** @var array<string, list<int>> */
    private array $focus = [];

    /** @var array<string, list<int>> */
    private array $titleKeys = [];

    /** @var array<string, list<int>> */
    private array $focusKeys = [];

    /** @var array<string, array<int, int>> word => page => number of words in the page's title key */
    private array $words = [];

    /** @var array<int, array{id: int, title: string, status: string, type: string, kind: string, text: string}> */
    private array $pages = [];

    /** @param iterable<array{id: int, title: ?string, focus?: ?string, status?: ?string, type?: ?string}> $pages */
    public function __construct(iterable $pages)
    {
        foreach ($pages as $page) {
            $type = (string) ($page['type'] ?? '');
            $id = (int) $page['id'];
            $title = html_entity_decode((string) ($page['title'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $focus = trim(explode(',', (string) ($page['focus'] ?? ''))[0]);
            $this->pages[$id] = ['id' => $id, 'title' => $title, 'status' => (string) ($page['status'] ?? 'publish'), 'type' => $type, 'kind' => self::kind($title), 'text' => ' '.VietnamesePhrase::text($title).' '];
            foreach ([[$title, 'titles', 'titleKeys'], [$focus, 'focus', 'focusKeys']] as [$text, $exact, $keys]) {
                if (($same = VietnamesePhrase::text($text)) !== '') {
                    $this->{$exact}[$same][] = $id;
                    $this->{$keys}[self::key($text)][] = $id;
                }
            }
            $words = explode(' ', self::key($title));
            foreach ($words as $word) {
                $this->words[$word][$id] = count($words);
            }
        }
    }

    /**
     * @return array{level: string, code: string, reason: string, article_id: int, title: string, status: string, type: string}|null
     */
    public function match(string $phrase): ?array
    {
        $text = VietnamesePhrase::text($phrase);
        $key = self::key($phrase);
        if ($text === '' || $this->pages === []) {
            return null;
        }
        $kind = self::kind($phrase);
        // One word is a subject, not a search ("balo"); one word and a workshop is a search ("xưởng may balo").
        $words = array_filter(explode(' ', $key), static fn (string $w): bool => $w !== '' && $w[0] !== '@');
        $specific = count($words) >= 2 || ($words !== [] && str_contains($key, '@xuong'));
        $sameTitle = $this->titles[$text] ?? [];
        $sameFocus = $this->focus[$text] ?? [];
        $searchTitle = $specific ? ($this->titleKeys[$key] ?? []) : [];
        $searchFocus = $specific ? ($this->focusKeys[$key] ?? []) : [];
        // A focus keyword only proves what the page is about when its title says the same: some are filled in wrongly.
        $covers = fn (int $id): bool => $this->titleCovers($id, $key);
        $agree = array_filter($searchFocus, fn (int $id): bool => $this->pages[$id]['kind'] === $kind && $covers($id) && $this->titleAdds($id, $key) <= self::SAME_ANGLE);
        $definition = $kind === 'plain' && $specific && ! str_contains($key, '@xuong') ? self::key($phrase.' là gì') : null;

        $best = null;
        foreach ([
            [$sameTitle, self::BLOCK, 'same_keyword', 'trùng tiêu đề'],
            [array_filter($sameFocus, $covers), self::BLOCK, 'same_keyword', 'trùng từ khóa chính'],
            [$searchTitle, self::BLOCK, 'same_intent', 'cùng ý định tìm kiếm'],
            [$agree, self::BLOCK, 'same_intent', 'cùng ý định tìm kiếm'],
            [$sameFocus, self::WARN, 'similar_intent', 'trùng từ khóa chính nhưng tiêu đề nói chuyện khác'],
            [$searchFocus, self::WARN, 'similar_intent', 'từ khóa chính gần giống'],
            [$definition === null ? [] : array_merge($this->titleKeys[$definition] ?? [], $this->focusKeys[$definition] ?? []), self::WARN, 'similar_intent', 'đã có bài giải thích khái niệm này'],
            [$specific ? $this->contained($text, $key, $kind) : [], self::WARN, 'similar_intent', 'tiêu đề đã nêu đủ cụm từ này'],
        ] as [$ids, $level, $code, $reason]) {
            foreach ($ids as $id) {
                $page = $this->pages[$id];
                $draft = ! in_array($page['status'], self::LIVE, true);
                $archive = in_array($page['type'], self::ARCHIVES, true);
                // A product or category page blocks its own name only: "Túi quà tặng trà sữa" does not answer "túi quà tặng".
                $close = in_array($page['type'], ['product', 'product_cat'], true) && ! in_array($id, $sameTitle, true);
                $doubt = $level === self::BLOCK && ! in_array($id, $sameTitle, true) ? $this->doubt($text, $id, $code) : null;
                $is = $draft || $archive || $close || $doubt !== null ? self::WARN : $level;
                if ($best !== null && ($best['level'] === self::BLOCK || $is === self::WARN)) {
                    continue;
                }
                $best = ['level' => $is, 'code' => match (true) {
                    $draft => 'existing_draft',
                    $archive => 'archive_page',
                    $page['type'] === 'product' => 'product_page',
                    $doubt !== null => 'similar_intent',
                    default => $code,
                }, 'reason' => $draft ? 'đang có bản nháp, nên viết tiếp bản nháp này' : ($doubt ?? $reason)]
                    + ['article_id' => $id, 'title' => $page['title'], 'status' => $page['status'], 'type' => $page['type']];
            }
            if (($best['level'] ?? null) === self::BLOCK) {
                break;
            }
        }

        return $best;
    }

    /** Why a page that looks like the same search may still be another one: then a person decides. */
    private function doubt(string $text, int $id, string $code): ?string
    {
        $said = ' '.$text.' ';
        $title = $this->pages[$id]['text'];
        if (preg_match('/ (what|of|and|how|with) /', $title) === 1 && preg_match('/ (what|of|and|how|with) /', $said) !== 1) {
            return 'trang đã có viết bằng tiếng Anh';
        }
        if ($code !== 'same_intent') {
            return null; // the same keyword: the wording of the title does not matter
        }

        return match (true) {
            preg_match('/^ top \d+ /', $title) === 1 && ! str_contains($said, ' top ') && str_contains(self::key($text), '@xuong') => 'trang đã có là bài xếp hạng các xưởng, không phải trang của xưởng',
            preg_match(self::DISTRICT, $title) === 1 && preg_match(self::DISTRICT, $said) !== 1 => 'trang đã có viết riêng cho một quận',
            str_contains($said, ' vai bo ') !== str_contains($title, ' vai bo ') && str_contains($said, ' canvas ') !== str_contains($title, ' canvas ') => 'vải bố và vải canvas: hai tên gọi, có thể là hai lượt tìm',
            preg_match('/ mot (chiec|cai) /', $said) === 1 => 'từ khóa hỏi về một chiếc, trang đã có nói về xưởng may',
            default => null,
        };
    }

    private function titleCovers(int $id, string $key): bool
    {
        foreach (explode(' ', $key) as $word) {
            if ($word !== '' && $word[0] !== '@' && ! isset($this->words[$word][$id])) {
                return false;
            }
        }

        return true;
    }

    /** Pages whose title says everything the phrase says, and at most two words more. @return list<int> */
    private function contained(string $text, string $key, string $kind): array
    {
        $words = explode(' ', $key);
        $sets = array_map(fn (string $w): array => $this->words[$w] ?? [], $words);
        usort($sets, static fn (array $a, array $b): int => count($a) <=> count($b));
        $out = [];
        foreach ($sets[0] ?? [] as $id => $size) {
            $page = $this->pages[$id];
            if ($page['type'] === 'product' || in_array($page['type'], self::ARCHIVES, true) || $page['kind'] !== $kind) {
                continue; // a product named after the phrase plus a customer or a colour is another page
            }
            foreach ($sets as $set) {
                if (! isset($set[$id])) {
                    continue 2;
                }
            }
            if ($this->otherWordSpeltAlike($id, $text)) {
                continue; // "máy may túi" is about the machine
            }
            if ($size - count($words) <= 2 || (substr_count($text, ' ') >= 3 && str_contains($page['text'], ' '.$text.' '))) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /** The phrase says "may", the title "máy". */
    private function otherWordSpeltAlike(int $id, string $text): bool
    {
        $said = explode(' ', $text);
        foreach (explode(' ', trim($this->pages[$id]['text'])) as $word) {
            if (preg_match('/[^\x00-\x7f]/', $word) === 1 && ! in_array($word, $said, true) && in_array(PlanningCandidatePoolService::fold($word), $said, true)) {
                return true;
            }
        }

        return false;
    }

    private function titleAdds(int $id, string $key): int
    {
        return count(array_diff(explode(' ', self::key($this->pages[$id]['title'])), explode(' ', $key)));
    }

    /** The search behind a phrase, stricter than intentKey: colour, price, fabric and order of words count. */
    public static function key(string $phrase): string
    {
        return VietnamesePhrase::intent($phrase, true);
    }

    private static function kind(string $phrase): string
    {
        $text = ' '.VietnamesePhrase::text($phrase).' ';

        return match (true) {
            VietnamesePhrase::isHowTo($text) => 'howto',
            preg_match(self::QUESTION, $text) === 1 => 'question',
            default => 'plain',
        };
    }
}
