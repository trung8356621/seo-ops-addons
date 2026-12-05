<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Routing;

/**
 * Skill Retrieval V1: separates write/execution requests ("đăng bài X", "xóa từ khóa trùng") from
 * look-alike read/analysis questions ("bài X đã đủ điều kiện đăng chưa?"). An execution request is
 * never answered by a read tool: it goes to an EXECUTE card (guidance/confirmation) or to "unsupported".
 */
final class ExecutionIntentDetector
{
    private const PREFIX = ['hay', 'giup', 'toi', 'minh', 'em', 'anh', 'chi', 'ban', 'vui', 'long', 'lam', 'on', 'please', 'can', 'could', 'you', 'pls',
        'cho', 'muon', 'want', 'to', 'need', 'i', 'we', 'ok', 'oke', 'okay', 'thoi', 'gio', 'now', 'then', 'roi', 'con', 'nho', 'hello', 'hi', 'ad', 'admin', 'luon', 'also', 'and'];

    /** @param list<string> $verbs @param list<string> $questionMarkers */
    public function __construct(private readonly array $verbs, private readonly array $questionMarkers = []) {}

    public static function fromCatalog(ToolCardCatalog $catalog): self
    {
        $section = $catalog->section('execution');

        return new self(array_map('strval', (array) ($section['verbs'] ?? [])), array_map('strval', (array) ($section['question_markers'] ?? [])));
    }

    /** V1.3: confirmation openers that may precede the verb in a follow-up ("great, go ahead and publish it"). */
    private const PREFIX_V13 = ['great', 'sure', 'yes', 'yeah', 'yep', 'go', 'ahead', 'alright', 'right', 'vang', 'da', 'u', 'uh', 'thanks', 'thank', 'oki', 'okie', 'chot', 'duoc'];

    /** V1.3: an explicit "do not / not yet / no need" before the request makes it a read, never an execution. */
    private const NEGATION_FOLDED = '/(?:^|[\s,.;:!])(?:dung|khoan(?: hay)?|chua can|khong can|ko can|k can|khoi|don\'?t|do not|no need to|not yet|hold off|wait,? (?:do not|don\'?t))\s/u';

    /** V1.3: advisory questions ("có nên xóa…", "should we unpublish…") are questions even without "?". */
    private const ADVISORY_FOLDED = '/(?:^|\s)(?:co nen|nen (?:xoa|sua|doi|go|dang|chuyen|publish|unpublish)\b.*\b(?:khong|ko|chua|k)\b|should (?:i|we|you)|would it be (?:better|ok)|is it (?:ok|safe|wise) to)/u';

    /** V1.3: object-led draft / publish requests where the verb is not at the head ("Bài 'X' hạ xuống bản nháp giùm mình"). */
    private const DRAFT_OBJECT_FOLDED = '/\b(?:(?:ve|xuong|thanh|lai) (?:ban )?nhap|(?:ve|lai|thanh) draft|back (?:to|as|into) (?:a )?draft|(?:to|into) draft|unpublish|revert(?:ed)? to draft|take (?:it |this |the \S+ )?down)\b/u';

    /** Publish needs an explicit push verb before "lên wp / web / sóng" ("sync bài lên wp" is not a publish), or "go live". */
    private const PUBLISH_OBJECT_FOLDED = '/\b(?:(?:dang|day|dua|cho|post|publish|xuat ban)\b(?:\s+\S+){0,10}?\s+len (?:wp|wordpress|web|website|site|song)|go live|make (?:it )?live|push (?:it )?live)\b/u';

    /** Past / stative / who-did-it context: "đã xuất bản", "ai publish", "bài đang ở bản nháp", "who moved X to draft". */
    private const STATIVE_FOLDED = '/\b(?:da|dang(?! (?:bai|len|tai|lai))|bi|duoc|ai|who|which|was|were|been|already|nhung bai|cac bai|bai nao|may bai|so bai)\b/u';

    private const ARTICLE_OBJECT_FOLDED = '/\b(?:bai|bai viet|article|articles|post|posts|page|draft|nhap|ban nhap|guide|review|huong dan)\b|["\'‘’“”]/u';

    public function isNegated(string $message): bool
    {
        return preg_match(self::NEGATION_FOLDED, ' '.trim(InputNormalizer::fold($message))) === 1;
    }

    public function isAdvisory(string $message): bool
    {
        return preg_match(self::ADVISORY_FOLDED, trim(InputNormalizer::fold($message))) === 1;
    }

    public function hasArticleObject(string $message): bool
    {
        return preg_match(self::ARTICLE_OBJECT_FOLDED, mb_strtolower($message).' '.InputNormalizer::fold($message)) === 1;
    }

    /** V1.3: the execution tool named by an object-led draft / publish request, or null. Draft wins over publish ("unpublish"). */
    public function executionTarget(string $message): ?string
    {
        $folded = trim(InputNormalizer::fold($message));
        if (! $this->hasArticleObject($message) || preg_match(self::STATIVE_FOLDED, $folded) === 1) {
            return null;
        }
        if (preg_match(self::DRAFT_OBJECT_FOLDED, $folded) === 1) {
            return 'seo_audit.draft_action';
        }

        return preg_match(self::PUBLISH_OBJECT_FOLDED, $folded) === 1 ? 'seo_audit.publish' : null;
    }

    /** V1.3 execution test: V1.1 head-verb test with confirmation openers, plus object-led draft/publish requests; never when negated or advisory. */
    public function isExecutionV13(string $message): bool
    {
        $folded = trim(InputNormalizer::fold($message));
        if ($folded === '' || $this->isNegated($message) || $this->isAdvisory($message) || $this->isQuestion($folded)) {
            return false;
        }
        if ($this->executionTarget($message) !== null) {
            return true;
        }
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', $folded, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $start = 0;
        while ($start < count($tokens) && in_array($tokens[$start], [...self::PREFIX, ...self::PREFIX_V13], true)) {
            $start++;
        }

        return $this->isExecution($this->tail($message, $start));
    }

    /** The message from its $start-th word on (openers removed), keeping the original diacritics. */
    private function tail(string $message, int $start): string
    {
        $words = preg_split('/[\s,.;:!]+/u', trim($message), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', array_slice($words, min($start, max(0, count($words) - 1))));
    }

    public function isExecution(string $message): bool
    {
        $text = trim(InputNormalizer::fold($message));
        if ($text === '' || $this->isQuestion($text)) {
            return false;
        }
        $lower = mb_strtolower(trim(class_exists(\Normalizer::class) ? (\Normalizer::normalize($message, \Normalizer::FORM_C) ?: $message) : $message));
        // With diacritics the verb must match as written ("đang" is not "đăng"); without diacritics the folded
        // form is used, and folded forms shared with common non-verbs need a write-object right after them.
        $accented = $text !== $lower;
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', $accented ? $lower : $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $start = 0;
        while ($start < count($tokens) && in_array(InputNormalizer::fold($tokens[$start]), self::PREFIX, true)) {
            $start++;
        }
        $headTokens = array_slice($tokens, $start, 4);
        $head = ' '.implode(' ', array_slice($headTokens, 0, 3)).' ';
        foreach ($this->verbs as $verb) {
            $v = $accented ? mb_strtolower($verb) : InputNormalizer::fold($verb);
            if (trim($v) === '' || ! str_contains($head, ' '.$v.' ')) {
                continue;
            }
            if (! $accented && in_array($v, self::AMBIGUOUS_FOLDED, true)) {
                $position = array_search($v, $headTokens, true);
                $next = $position === false ? null : ($headTokens[$position + 1] ?? null);
                if ($next === null || (! in_array($next, self::WRITE_OBJECTS, true) && ! ctype_digit($next))) {
                    continue;
                }
            }

            return true;
        }

        return false;
    }

    /** Folded verb forms that collide with frequent non-verbs: dang (đang/đăng), dat (đạt/đặt), doi (đợi/đội/đổi), dua (dừa/đưa), gan (gần/gắn). */
    private const AMBIGUOUS_FOLDED = ['dang', 'dat', 'doi', 'dua', 'gan', 'chuyen'];

    private const WRITE_OBJECTS = ['bai', 'len', 'tai', 'link', 'lien', 'lich', 'lai', 'cac', 'nhung', 'tu', 'trang', 'vao', 'sang', 'muc', 'ten', 'title', 'meta', 'focus', 'keyword', 'kw', 'draft', 'nhap', 'internal', 'toan', 'het', 'tat'];

    private function isQuestion(string $folded): bool
    {
        if (str_contains($folded, '?')) {
            return true;
        }
        if (preg_match('/^(?:which|what|how|is|are|does|do|did|should|can i|could i|when|where|who|why|liet ke|cho (?:toi|minh) xem|xem)\b/u', $folded) === 1) {
            return true;
        }
        // V1.1: an interrogative anywhere ("chuyển sang kw: kw nào chưa vào nhóm") makes it a question.
        if (preg_match('/\b(?:bao nhieu|the nao|nhu the nao|o dau|khi nao|vi sao|tai sao|nao|which|what)\b/u', $folded) === 1) {
            return true;
        }

        return preg_match('/\b(?:khong|chua|nao|gi|sao|chu|ha|ko|k|nhi)\s*$/u', $folded) === 1;
    }
}
