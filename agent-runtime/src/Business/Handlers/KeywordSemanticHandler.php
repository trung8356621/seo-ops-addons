<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Business\Handlers;

use Omnichannel\Addons\AgentRuntime\Business\BusinessAnswer;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRequest;
use Omnichannel\Addons\AgentRuntime\Business\BusinessMessageInput;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponse;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordGroup\KeywordGroupReadModel;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularySemanticIndexService;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularySemanticRetrievalService;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordQuality\KeywordQualityService;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordGroupSchema;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordUiInventoryQuery;

/**
 * Batch A (Keyword & Semantic). Each method delegates to the canonical service used by the
 * Keyword workspace pages; it only shapes the read result.
 */
final class KeywordSemanticHandler
{
    /** KW09 — keyword quality flags from the Keyword Quality scan. */
    public function keywordQuality(BusinessCapabilityRequest $request): AgentResponse
    {
        return $this->presentKeywordQuality(app(KeywordQualityService::class)->summary($request->siteId));
    }

    /** @param array<string, mixed> $summary  KeywordQualityService::summary() contract */
    public function presentKeywordQuality(array $summary): AgentResponse
    {
        $key = 'biz.keyword.quality';
        $service = 'KeywordQualityService::summary';
        $total = (int) ($summary['total'] ?? 0);
        $scanned = (int) ($summary['scanned'] ?? 0);
        $status = $summary['scan_status'] ?? null;

        if ($total === 0) {
            return BusinessAnswer::notice($key, BusinessAnswer::EMPTY,
                'Website này chưa có keyword nào trong kho keyword, nên chưa có gì để đánh giá chất lượng.', $service);
        }
        if ($scanned === 0) {
            return BusinessAnswer::make($key, BusinessAnswer::NOT_SYNCED, 'Chất lượng keyword', $service)
                ->line(sprintf('Kho có %d keyword nhưng chưa chạy lần quét chất lượng nào, nên chưa biết keyword nào có vấn đề (không phải là 0 vấn đề).', $total))
                ->note('Lần quét được chạy từ trang Keyword → Chất lượng keyword. Agent không tự chạy quét.')
                ->toResponse();
        }

        $rows = [];
        foreach ((array) ($summary['tags'] ?? []) as $tag) {
            if ((int) ($tag['count'] ?? 0) <= 0) {
                continue;
            }
            $rows[] = [
                'code' => (string) $tag['code'],
                'label' => (string) ($tag['label'] ?? $tag['code']),
                'count' => (int) $tag['count'],
                'percent' => number_format((float) ($tag['percent'] ?? 0), 1).'%',
                'percent_value' => round((float) ($tag['percent'] ?? 0), 4),
            ];
        }
        usort($rows, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        $tagged = (int) ($summary['unique_tagged'] ?? 0);

        $answer = BusinessAnswer::make($key, $tagged > 0 ? BusinessAnswer::OK : BusinessAnswer::EMPTY, 'Chất lượng keyword', $service)
            ->line(sprintf('Đã quét %d/%d keyword. %d keyword (%s%%) có ít nhất một cờ chất lượng; %d keyword đang được loại trừ khỏi phân tích.',
                min($scanned, $total), $total, $tagged, number_format((float) ($summary['unique_tagged_percent'] ?? 0), 1), (int) ($summary['unique_excluded'] ?? 0)))
            ->summary([
                'total_keywords' => $total,
                'scanned_keywords' => min($scanned, $total),
                'tagged_keywords' => $tagged,
                'tagged_percent' => round((float) ($summary['unique_tagged_percent'] ?? 0), 4),
                'excluded_keywords' => (int) ($summary['unique_excluded'] ?? 0),
                'scan_status' => $status,
                'scan_stale' => ($summary['scan_stale'] ?? false) === true,
            ])
            ->dataset('keyword_quality_report', 'report', array_map(static fn (array $r): array => [
                'code' => $r['code'], 'label' => $r['label'], 'count' => $r['count'], 'percent' => $r['percent_value'],
            ], $rows), null, PHP_INT_MAX);
        if ($scanned < $total) {
            $answer->note(sprintf('%d keyword chưa được quét — số liệu trên chưa phủ toàn bộ kho.', $total - $scanned));
        }
        if (($summary['scan_stale'] ?? false) === true) {
            $answer->note('Lần quét gần nhất đã cũ hơn bộ phân loại hiện tại; nên quét lại trước khi dọn keyword.');
        }
        if (($summary['scan_error'] ?? null) !== null) {
            $answer->note('Lần quét gần nhất kết thúc có lỗi; một phần kết quả có thể thiếu.');
        }
        if (in_array($status, ['queued', 'running'], true)) {
            $answer->note('Đang có lần quét chạy; số liệu có thể thay đổi.');
        }
        $answer->note('Cờ chất lượng là gợi ý để rà soát. Agent không xóa, ẩn hay gộp keyword.');

        return $answer->toResponse();
    }

    /** KW03 — keyword clusters (Keyword Groups) as built by the grouping workspace. */
    public function keywordClusters(BusinessCapabilityRequest $request): AgentResponse
    {
        if (! KeywordGroupSchema::tablesReady()) {
            return BusinessAnswer::notice('biz.keyword.clusters', BusinessAnswer::UNSUPPORTED,
                'Chức năng nhóm keyword chưa được cài trên hệ thống này.', 'KeywordGroupReadModel');
        }
        $model = app(KeywordGroupReadModel::class);
        $language = $request->dataLanguage !== null && $request->dataLanguage !== 'all' ? $request->dataLanguage : null;
        $variants = $language !== null ? [$language] : null;
        $asks = self::asksForUnassigned($request->message);
        if ($asks === 'topic') {
            return $this->keywordsWithoutTopic($request->siteId, $variants);
        }
        $unassigned = $model->unassignedCount($request->siteId, $variants, $language);
        if ($asks === 'group') {
            return $this->presentUnassignedKeywords('group', $unassigned, $model->unassignedPage($request->siteId, BusinessAnswer::MAX_ROWS, 0, $variants, $language));
        }
        $page = $model->paginateGroups($request->siteId, 1, 50, $variants, $language);

        return $this->presentKeywordClusters(
            $model->groupCount($request->siteId, $variants, $language),
            $unassigned,
            array_values($page->items()),
        );
    }

    /**
     * "Từ khóa chưa được gán chủ đề" -> 'topic' (Topic membership); "chưa thuộc nhóm" / "unassigned keywords" -> 'group'
     * (Keyword Group membership). Null when the question is not about unassigned keywords.
     */
    public static function asksForUnassigned(string $message): ?string
    {
        $text = mb_strtolower($message);
        if (preg_match('/(?:từ khóa|từ khoá|keyword)s?(?: nào)? (?:chưa|không) (?:được )?(?:gán|thuộc|vào|có|nằm trong)(?: vào)? (nhóm|chủ đề|topic)/u', $text, $m) === 1) {
            return $m[1] === 'nhóm' ? 'group' : 'topic';
        }

        return preg_match('/unassigned keywords?/u', $text) === 1 ? 'group' : null;
    }

    /** Site keywords with no Topic membership (seo_topic_keywords), one bounded page plus the exact total. */
    private function keywordsWithoutTopic(int $siteId, ?array $languageVariants): AgentResponse
    {
        // seo_topic_keywords lives on the keyword connection (SEO database), not the default one.
        $connection = app(KeywordUiInventoryQuery::class)->baseQuery($siteId, null)->getConnection();
        if (! $connection->getSchemaBuilder()->hasTable('seo_topic_keywords')) {
            return BusinessAnswer::notice('biz.keyword.clusters', BusinessAnswer::UNSUPPORTED,
                'Topical Map chưa được cài trên hệ thống này.', 'seo_topic_keywords');
        }
        $assigned = $connection->table('seo_topic_keywords')->where('site_id', $siteId)->select('keyword_id');
        $base = fn () => app(KeywordUiInventoryQuery::class)->baseQuery($siteId, $languageVariants)->whereNotIn('id', $assigned);
        $total = (int) $base()->count();
        $page = [];
        foreach ($base()->orderBy('phrase')->orderBy('id')->limit(BusinessAnswer::MAX_ROWS)->get(['id', 'phrase']) as $row) {
            $phrase = trim((string) $row->phrase);
            if ((int) $row->id > 0 && $phrase !== '') {
                $page[] = ['keyword_id' => (int) $row->id, 'phrase' => $phrase];
            }
        }

        return $this->presentUnassignedKeywords('topic', $total, $page);
    }

    /** @param list<array{keyword_id: int, phrase: string}> $page */
    public function presentUnassignedKeywords(string $by, int $total, array $page): AgentResponse
    {
        $topic = $by === 'topic';
        $service = $topic ? 'KeywordUiInventoryQuery - seo_topic_keywords' : 'KeywordGroupReadModel::unassignedPage';
        $answer = BusinessAnswer::make('biz.keyword.clusters', $total > 0 ? BusinessAnswer::OK : BusinessAnswer::EMPTY, $topic ? 'Keyword chưa thuộc chủ đề' : 'Keyword chưa thuộc nhóm', $service)
            ->line($total > 0
                ? sprintf($topic ? '%d keyword chưa được gán vào chủ đề (Topic) nào.' : '%d keyword chưa thuộc Keyword Group nào.', $total)
                : ($topic ? 'Mọi keyword đã được gán vào một chủ đề.' : 'Mọi keyword đã thuộc ít nhất một Keyword Group.'))
            ->summary([$topic ? 'keywords_without_topic' : 'unassigned_keywords' => $total])
            ->dataset('keyword', 'entity', array_map(static fn (array $k): array => [
                'ref' => 'keyword:'.$k['keyword_id'],
                'phrase' => $k['phrase'],
            ], $page), $total);

        return $answer->note('Danh sách sắp theo từ khóa (A–Z). Agent không tự gán nhóm hay chủ đề.')->toResponse();
    }

    /** @param list<array<string, mixed>> $groups  KeywordGroupReadModel::paginateGroups() rows */
    public function presentKeywordClusters(int $groupCount, int $unassigned, array $groups): AgentResponse
    {
        $key = 'biz.keyword.clusters';
        $service = 'KeywordGroupReadModel::paginateGroups';
        if ($groupCount === 0) {
            return BusinessAnswer::make($key, BusinessAnswer::NOT_SYNCED, 'Nhóm keyword', $service)
                ->summary(['group_count' => 0, 'unassigned_keywords' => $unassigned])
                ->line($unassigned > 0
                    ? sprintf('Website chưa có nhóm keyword nào; %d keyword đang chưa thuộc nhóm. Chưa chạy gom nhóm thì chưa có cụm để phân tích.', $unassigned)
                    : 'Website chưa có keyword và chưa có nhóm keyword nào.')
                ->note('Gom nhóm được chạy từ trang Keyword → Nhóm keyword. Agent không tự gom nhóm.')
                ->toResponse();
        }
        $rows = [];
        $items = [];
        foreach ($groups as $group) {
            $members = array_slice(array_map(static fn (array $m): string => (string) ($m['phrase'] ?? ''), (array) ($group['members'] ?? [])), 0, 5);
            $items[] = [
                'ref' => isset($group['id']) && is_scalar($group['id']) ? 'keyword_group:'.$group['id'] : null,
                'name' => (string) ($group['name'] ?? ''),
                'representative_phrase' => (string) ($group['representative_phrase'] ?? ''),
                'member_count' => (int) ($group['member_count'] ?? 0),
                'topic_count' => (int) ($group['topic_count'] ?? 0),
                'is_manual' => (bool) ($group['is_manual'] ?? false),
                'sample_phrases' => array_values(array_filter($members)),
            ];
            $rows[] = [
                'name' => (string) ($group['name'] ?? ''),
                'representative' => (string) ($group['representative_phrase'] ?? ''),
                'members' => (int) ($group['member_count'] ?? 0),
                'topics' => (int) ($group['topic_count'] ?? 0),
                'source' => ($group['is_manual'] ?? false) ? 'thủ công' : 'tự động',
                'sample' => implode(', ', array_filter($members)),
            ];
        }

        return BusinessAnswer::make($key, BusinessAnswer::OK, 'Nhóm keyword', $service)
            ->line(sprintf('Website có %d nhóm keyword; %d keyword chưa thuộc nhóm nào.', $groupCount, $unassigned))
            ->summary(['group_count' => $groupCount, 'unassigned_keywords' => $unassigned])
            ->dataset('keyword_group', 'entity', $items, $groupCount)
            ->note('Nhóm là kết quả gom nhóm đã lưu; Agent không tạo, gộp hay tách nhóm.')
            ->toResponse();
    }

    /** KW11 — semantic vocabulary for a focus keyword (same retrieval as the article editor). */
    public function semanticVocabulary(BusinessCapabilityRequest $request): AgentResponse
    {
        $key = 'biz.keyword.vocabulary';
        $focus = BusinessMessageInput::subject($request->message);
        if ($focus === null) {
            return BusinessAnswer::notice($key, BusinessAnswer::MISSING_DATA,
                'Hãy cho biết keyword trọng tâm, ví dụ: Từ vựng ngữ nghĩa cho "balo laptop".', 'VocabularySemanticRetrievalService');
        }
        if (! VocabularySemanticIndexService::enabled()) {
            return BusinessAnswer::notice($key, BusinessAnswer::UNSUPPORTED,
                'Truy xuất từ vựng ngữ nghĩa chưa được bật trên hệ thống này, nên chưa có dữ liệu từ vựng.', 'VocabularySemanticRetrievalService');
        }

        return $this->presentSemanticVocabulary($focus, app(VocabularySemanticRetrievalService::class)->retrieve($request->siteId, $focus));
    }

    /** @param list<array{keyword_id:int, phrase:string, score:float, heading:string}> $hits */
    public function presentSemanticVocabulary(string $focus, array $hits): AgentResponse
    {
        $key = 'biz.keyword.vocabulary';
        $service = 'VocabularySemanticRetrievalService::retrieve';
        if ($hits === []) {
            return BusinessAnswer::make($key, BusinessAnswer::EMPTY, 'Từ vựng ngữ nghĩa', $service)
                ->summary(['focus' => $focus])
                ->dataset('keyword', 'entity', [])
                ->line(sprintf('Không tìm thấy từ vựng đã gắn tag Vocabulary đủ gần với "%s" trên website này.', $focus))
                ->note('Kết quả rỗng có thể do website chưa có từ vựng cho chủ đề này, chỉ mục đang trễ, hoặc dịch vụ ngữ nghĩa tạm không phản hồi — không có nghĩa chủ đề đã đủ từ vựng.')
                ->toResponse();
        }
        $rows = array_map(static fn (array $h): array => [
            'phrase' => $h['phrase'],
            'heading' => $h['heading'],
            'score' => number_format((float) $h['score'], 2),
        ], $hits);

        return BusinessAnswer::make($key, BusinessAnswer::OK, 'Từ vựng ngữ nghĩa', $service)
            ->line(sprintf('%d từ vựng gần nhất với "%s" (chỉ lấy keyword đang có tag Vocabulary của website).', count($rows), $focus))
            ->summary(['focus' => $focus])
            ->dataset('keyword', 'entity', array_map(static fn (array $h): array => [
                'ref' => isset($h['keyword_id']) ? 'keyword:'.(int) $h['keyword_id'] : null,
                'phrase' => (string) $h['phrase'],
                'heading' => (string) $h['heading'],
                'score' => round((float) $h['score'], 4),
            ], $hits))
            ->note('Độ gần là điểm tương đồng ngữ nghĩa, không phải search volume hay thứ hạng.')
            ->toResponse();
    }
}
