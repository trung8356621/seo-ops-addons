<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCandidatePoolService;

/**
 * What a Manager should know before topics exchange websites. Read only, no AI: the approved direction is compared with
 * the topic word by word, so a warning is a reason to look, never a verdict, and nothing here refuses an exchange.
 */
final class TopicSwapChecks
{
    private const C = 'omi_seo_ai';

    /** "không" alone is not a refusal: "vải không dệt" is a product. */
    private const REFUSES = '/(^|\s)(không (viết|làm|nhận|bán|phụ trách|cạnh tranh|mở rộng|nhắm|tập trung|khai thác|đi sâu|sản xuất|trùng|lấn|bao gồm|dành|phục vụ)|tránh|hạn chế|loại trừ|nhường)(\s|$)/u';

    /**
     * @param  array{moves: list<array{topic_id: string, name: string, from: int, to: int}>, before: array<int, array<string, mixed>>, after: array<int, array<string, mixed>>}  $plan
     * @return array{moves: list<array<string, mixed>>, sites: list<array<string, mixed>>}
     */
    public function forPlan(array $plan): array
    {
        $ids = array_keys($plan['before']);
        $domains = Site::query()->whereIn('id', $ids)->pluck('domain', 'id')->all();
        $rows = DB::connection(self::C)->table('seo_site_foundations')->whereIn('site_id', $ids)->get()->keyBy('site_id');
        $direction = static function (int $id) use ($rows): ?string {
            $r = $rows->get($id);
            $text = trim((string) ($r->group_direction ?? ''));

            return $text !== '' && ($r->group_direction_confirmed_at ?? null) !== null ? $text : null;
        };
        $moves = [];
        foreach ($plan['moves'] as $m) {
            $topic = array_column($plan['after'][$m['to']]['directions'], null, 'id')[$m['topic_id']];
            $to = (string) ($domains[$m['to']] ?? 'website nhận');
            $from = (string) ($domains[$m['from']] ?? 'website cũ');
            $arriving = array_column(array_filter($plan['moves'], static fn (array $x): bool => $x['to'] === $m['to']), 'topic_id');
            $stay = array_column(array_filter($plan['after'][$m['to']]['directions'], static fn (array $d): bool => ! in_array($d['id'], $arriving, true)), 'name');
            $warnings = $this->directionWarnings($topic, $direction($m['to']), (string) $plan['before'][$m['to']]['body']['restrictions'], $to, $stay);
            $keywords = $this->linkedKeywords($m['from'], $m['topic_id']);
            if ($keywords > 0) {
                $warnings[] = ['code' => 'keywords_stay', 'count' => $keywords, 'message' => "{$keywords} từ khóa đang gắn với chủ đề này ở lại {$from}."];
            }
            if ($from !== '' && mb_stripos((string) json_encode($topic, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $from) !== false) {
                $warnings[] = ['code' => 'names_old_website', 'message' => "Nội dung chủ đề còn nhắc tới {$from}. Sửa chủ đề sau khi chuyển."];
            }
            $key = static fn (int $id): string => trim((string) ($rows->get($id)->industry_context_key ?? ''));
            if ($key($m['from']) !== '' && $key($m['to']) !== '' && $key($m['from']) !== $key($m['to'])) {
                $warnings[] = ['code' => 'other_industry', 'message' => "{$to} thuộc ngành khác, nhóm kiến thức của chủ đề không có trong ngành đó."];
            }
            $moves[] = $m + ['warnings' => $warnings];
        }
        $count = static fn (array $body): int => count(array_filter($body['directions'], static fn (array $d): bool => $d['status'] === 'active'));
        $sites = [];
        foreach ($plan['before'] as $id => $active) {
            $sites[] = ['site_id' => $id, 'domain' => $domains[$id] ?? null, 'version' => $active['version'], 'direction' => $direction($id), 'topics_before' => $count($active['body']), 'topics_after' => $count($plan['after'][$id] ?? $active['body'])];
        }

        return ['moves' => $moves, 'sites' => $sites];
    }

    /**
     * Restrictions are often long and name what belongs to the other websites next to words this website lives on
     * ("vật liệu", "đặt may"). Words it uses for its own topics and direction are therefore no sign of a refused topic.
     *
     * @param  array<string, mixed>  $topic
     * @param  list<string>  $own  names of the topics that stay on the website
     * @return list<array{code: string, message: string}>
     */
    private function directionWarnings(array $topic, ?string $direction, string $restrictions, string $to, array $own = []): array
    {
        if ($direction === null) {
            return [['code' => 'direction_missing', 'message' => "{$to} chưa có định hướng được duyệt nên chưa so được."]];
        }
        $says = [];
        $refuses = [$restrictions];
        foreach (preg_split('/[.;\n•]+/u', $direction) ?: [] as $sentence) {
            if (preg_match(self::REFUSES, mb_strtolower($sentence)) === 1) {
                $refuses[] = $sentence;
            } else {
                $says[] = $sentence;
            }
        }
        if (self::mentions(implode(' | ', $refuses), [$topic['name']], implode(' | ', [...$says, ...$own]))) {
            return [['code' => 'direction_refuses', 'message' => "Phần giới hạn trong định hướng hoặc chiến lược của {$to} có nhắc tới mảng này. Xem kỹ trước khi chuyển."]];
        }
        if (! self::mentions(implode(' | ', $says), [$topic['name'], ...$topic['keywords_hint']])) {
            return [['code' => 'direction_silent', 'message' => "Định hướng đã duyệt của {$to} không nhắc tới mảng này (so theo từ ngữ). Chủ đề có thể không hợp với website."]];
        }

        return [];
    }

    /**
     * True when the text shares two or more consecutive words with one of the phrases, at least one of them specific
     * ("túi canvas", not "may balo"). A phrase made of general words only has nothing more specific to share.
     *
     * @param  list<string>  $phrases
     * @param  string  $except  words shared with this text do not count
     */
    public static function mentions(string $text, array $phrases, string $except = ''): bool
    {
        // "|" keeps two sentences apart; fold() would join them.
        $split = static fn (string $t): array => array_map(static fn (string $p): string => ' '.PlanningCandidatePoolService::fold($p).' ', explode('|', $t));
        $parts = $split($text);
        $known = $split($except);
        foreach ($phrases as $phrase) {
            $words = array_values(array_filter(explode(' ', PlanningCandidatePoolService::fold($phrase)), static fn (string $w): bool => $w !== ''));
            $general = array_diff($words, PlanningCandidatePoolService::GENERIC_WORDS) === [];
            for ($i = 0; $i + 1 < count($words); $i++) {
                $pair = [$words[$i], $words[$i + 1]];
                if (! $general && array_diff($pair, PlanningCandidatePoolService::GENERIC_WORDS) === []) {
                    continue;
                }
                $has = static fn (string $part): bool => str_contains($part, ' '.implode(' ', $pair).' ');
                if (array_filter($parts, $has) !== [] && array_filter($known, $has) === []) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Keywords of the website the Keyword Foundation linked to this topic (approved values only). */
    private function linkedKeywords(int $siteId, string $topicId): int
    {
        if (! Schema::connection(self::C)->hasTable('seo_object_assessments')) {
            return 0;
        }

        return DB::connection(self::C)->table('seo_object_assessments')->where('site_id', $siteId)->where('object_type', 'keyword')
            ->where('field', 'strategy_directions')->whereNull('superseded_at')->where('value', 'like', '%"'.$topicId.'"%')->distinct()->count('object_id');
    }
}
