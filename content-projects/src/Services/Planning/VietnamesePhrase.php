<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Normalizer;

/**
 * Reads what a Vietnamese phrase searches for. Text is folded so that "tui vai" and "túi vải" meet, but a word whose
 * marks give it another meaning is kept apart: "máy" is not "may", "lụa" is not "lựa", "sữa" is not "sửa".
 */
final class VietnamesePhrase
{
    /** Folded word the rules below act on => the spellings they mean. Another accented spelling is another word. */
    private const MEANT = [
        'may' => ['may'], 'xuong' => ['xưởng'], 'cong' => ['công'], 'co' => ['cơ'], 'so' => ['sở'], 'nha' => ['nhà'], 'san' => ['sản'], 'xuat' => ['xuất'],
        'gia' => ['gia', 'giá'], 'dat' => ['đặt'], 'dich' => ['dịch'], 'vu' => ['vụ'], 'ty' => ['ty'],
        'cac' => ['các'], 'loai' => ['loại'], 'mau' => ['mẫu'], 'kieu' => ['kiểu'], 'dong' => ['dòng'], 'tai' => ['tại'], 'o' => ['ở'], 'cho' => ['cho'], 'va' => ['và'],
        'cua' => ['của'], 'mot' => ['một'], 'chiec' => ['chiếc'], 'dep' => ['đẹp'], 're' => ['rẻ'], 'xach' => ['xách'], 'dang' => ['dáng', 'đang'], 'dung' => ['đựng', 'dùng'],
        'de' => ['để'], 'ma' => ['mà'], 'lua' => ['lựa'], 'chon' => ['chọn'], 'lam' => ['làm'],
        'vai' => ['vải'], 'bo' => ['bố'], 'det' => ['dệt'], 'sua' => ['sửa'], 'meo' => ['mẹo'], 'cach' => ['cách'], 'huong' => ['hướng'], 'dan' => ['dẫn'], 'goi' => ['gợi'], 'y' => ['ý'],
    ];

    /** Two words that are one idea, before their parts are read on their own. */
    private const TOGETHER = [
        ' cong so ' => ' congso ', ' cong nghe ' => ' congnghe ', ' cong nghiep ' => ' congnghiep ', ' cong trinh ' => ' congtrinh ', ' cong nhan ' => ' congnhan ', ' cong dụng ' => ' congdung ',
        ' cach nhiet ' => ' cachnhiet ', ' cach am ' => ' cacham ', ' gia dinh ' => ' giadinh ', ' gia dụng ' => ' giadung ', ' nha máy ' => ' xuong ', ' nha may may ' => ' xuong may ',
        ' su dụng ' => ' su dung ', ' ba lo ' => ' balo ', ' chat lieu vai ' => ' vai ', ' vai bo ' => ' canvas ', ' có ' => ' ',
    ];

    private const FILLER_PHRASES = [
        'chat luong cao', 'cao cap', 'gia re', 'gia si', 'gia thap', 'gia tot', 'theo yeu cau', 'uy tin', 'chinh hang', 'hang dau', 'chuyen nghiep',
        'so luong lon', 'hop phat', 'ho chi minh', 'tp hcm', 'viet nam', 'thoi thuong', 'hien nay', 'tai xuong', 'san pham', 'tuy chon', 'phuong an', 'vi du',
        'nhu cau su dung', 'don vi',
    ];

    private const COLOURS = ['xanh duong', 'xanh la', 'xanh', 'den', 'do', 'hong'];

    /** Folded words that do not make two phrases different searches. */
    private const FILLER_WORDS = ['cac', 'loai', 'mau', 'kieu', 'dong', 'tai', 'o', 'tphcm', 'hcm', 'hp', 'cho', 'va', 'cua', 'mot', 'chiec', 'dep', 're', 'xach', 'dang', 'dung', 'de', 'ma', 'lua', 'chon', 'lam'];

    /** Folded words for "a workshop that makes it": looking for one is one search whatever the wording. */
    private const SUPPLIER_WORDS = ['xuong', 'cong', 'ty', 'co', 'so', 'nha', 'may', 'san', 'xuat', 'gia', 'dat', 'dich', 'vu'];

    /** A how-to keeps its verb: "cách may balo" is not a search for a workshop. */
    private const HOWTO = '/ (cach|huong dan|goi y|bao quan|sua|ky thuat|quy trinh|meo|kinh nghiem|checklist|kiem tra|tieu chuan|bang gia|bao gia) /';

    /** Lower case, folded, one space; words with another meaning keep their marks. */
    public static function text(string $phrase): string
    {
        $phrase = mb_strtolower(class_exists(Normalizer::class) ? (Normalizer::normalize($phrase, Normalizer::FORM_C) ?: $phrase) : $phrase);
        static $known = []; // the pages of one website repeat a few thousand words
        $out = [];
        foreach (preg_split('/[^\p{L}\p{M}\p{N}]+/u', $phrase, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (! isset($known[$word])) {
                $folded = PlanningCandidatePoolService::fold($word);
                $known[$word] = $folded !== $word && isset(self::MEANT[$folded]) && ! in_array(self::toneOnMainVowel($word), self::MEANT[$folded], true) ? $word : $folded;
            }
            $out[] = $known[$word];
        }

        return implode(' ', array_filter($out, static fn (string $w): bool => $w !== ''));
    }

    public static function isHowTo(string $text): bool
    {
        return preg_match(self::HOWTO, strtr($text, [' cach nhiet ' => ' ', ' cach am ' => ' '])) === 1;
    }

    /**
     * What a phrase searches for, without word order, praise, place or the many names of a workshop: two phrases with
     * the same key are one search. $strict (against pages that exist) also tells colour, price and fabric apart.
     */
    public static function intent(string $phrase, bool $strict = false): string
    {
        $text = ' '.self::text($phrase).' ';
        $text = (string) preg_replace('/ la gi .*$/', ' la gi ', $text); // "X là gì? Đặc điểm…" asks what X is
        $text = (string) preg_replace('/ \d+ (mau|kieu) /', ' ', $text); // "500 mẫu túi…" is a list of the same thing
        $howto = self::isHowTo($text);
        $text = strtr($text, self::TOGETHER);
        $marks = [];
        if ($strict) {
            if (preg_match('/ vai (\S+ ){0,2}(may|lam) (balo|tui|cap|vi) /', $text) === 1) {
                $marks[] = '@vai'; // "vải may túi" is the fabric, "may túi vải" the bag
            }
        } else {
            foreach (self::COLOURS as $colour) {
                $text = str_replace([' màu '.$colour.' ', ' mau '.$colour.' '], ' ', $text);
            }
        }
        foreach (self::FILLER_PHRASES as $filler) {
            $text = str_replace(' '.$filler.' ', ' ', $text);
        }
        if ($strict && ! $howto && preg_match('/ gia (?!cong )/', $text) === 1) {
            $marks[] = '@gia';
        }
        $words = array_values(array_unique(array_filter(explode(' ', trim($text)), static fn (string $w): bool => $w !== '')));
        if (! $howto) {
            $kept = array_values(array_diff($words, self::SUPPLIER_WORDS));
            $words = $kept === $words ? $words : array_merge($kept, ['@xuong']);
        }
        if (array_intersect(['canvas', 'det'], $words) !== []) {
            $words = array_diff($words, ['vai']);
        }
        $words = array_values(array_diff($words, self::FILLER_WORDS, $howto ? ['cach', 'huong', 'dan', 'goi', 'y'] : []));
        if ($howto) {
            $words[] = '@cach';
        }
        $words = array_merge($words, $marks);
        sort($words);

        return implode(' ', $words);
    }

    /** "hoà" and "hòa" are one word; "loại" has only one spelling. */
    private static function toneOnMainVowel(string $word): string
    {
        $old = ['oà' => 'òa', 'oá' => 'óa', 'oả' => 'ỏa', 'oã' => 'õa', 'oạ' => 'ọa', 'uỳ' => 'ùy', 'uý' => 'úy', 'uỷ' => 'ủy', 'uỹ' => 'ũy', 'uỵ' => 'ụy'];
        $end = mb_substr($word, -2);

        return isset($old[$end]) ? mb_substr($word, 0, -2).$old[$end] : $word;
    }
}
