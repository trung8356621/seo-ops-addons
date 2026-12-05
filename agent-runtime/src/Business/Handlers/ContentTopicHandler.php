<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Business\Handlers;

use Omnichannel\Addons\AgentRuntime\Business\BusinessAnswer;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRequest;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponse;
use Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicalMapReadModel;

/**
 * Batch B (Content & Topic). Delegates to the Topical Map read model used by /seo/topical-map.
 */
final class ContentTopicHandler
{
    /** CP02 — Topical Map overview (Site → Tag → Topic, coverage per Topic). */
    public function topicalMap(BusinessCapabilityRequest $request): AgentResponse
    {
        return $this->presentTopicalMap(app(TopicalMapReadModel::class)->overview($request->siteId)->toArray(), false);
    }

    /** CP02 coverage view — Topics that no article covers yet. */
    public function topicGaps(BusinessCapabilityRequest $request): AgentResponse
    {
        return $this->presentTopicalMap(app(TopicalMapReadModel::class)->overview($request->siteId)->toArray(), true);
    }

    /** @param array<string, mixed> $overview  TopicalMapOverview::toArray() */
    public function presentTopicalMap(array $overview, bool $gapsOnly): AgentResponse
    {
        $key = $gapsOnly ? 'biz.topic.gaps' : 'biz.topic.map';
        $service = 'TopicalMapReadModel::overview';
        $topics = array_values(array_filter((array) ($overview['topics'] ?? []), 'is_array'));
        $summary = (array) ($overview['summary'] ?? []);
        $topicCount = (int) ($summary['topic_count'] ?? count($topics));
        if ($topicCount === 0) {
            return BusinessAnswer::make($key, BusinessAnswer::NOT_SYNCED, 'Topical Map', $service)
                ->summary(['topic_count' => 0])
                ->line('Website chưa có Topic nào trong Topical Map (chưa gom nhóm keyword thành Topic), nên chưa có bản đồ chủ đề để phân tích.')
                ->toResponse();
        }

        $rows = [];
        $items = [];
        $uncovered = 0;
        foreach ($topics as $topic) {
            $articles = (int) ($topic['article_count'] ?? 0);
            if ($articles === 0) {
                $uncovered++;
            }
            if ($gapsOnly && $articles > 0) {
                continue;
            }
            $tags = array_filter(array_map(static fn ($t): string => is_array($t) ? (string) ($t['name'] ?? $t['label'] ?? '') : '', (array) ($topic['tags'] ?? [])));
            $rows[] = [
                'name' => (string) ($topic['name'] ?? ''),
                'keywords' => (int) ($topic['keyword_count'] ?? 0),
                'articles' => $articles,
                'coverage' => (string) ($topic['coverage'] ?? ''),
                'status' => (string) ($topic['status'] ?? ''),
                'tags' => implode(', ', $tags),
            ];
            $ref = isset($topic['id']) && is_scalar($topic['id']) ? 'topic:'.$topic['id'] : null;
            $items[] = $gapsOnly ? [
                'subject_ref' => $ref,
                'name' => (string) ($topic['name'] ?? ''),
                'keyword_count' => (int) ($topic['keyword_count'] ?? 0),
                'coverage' => $topic['coverage'] ?? null,
                'status' => $topic['status'] ?? null,
            ] : [
                'ref' => $ref,
                'name' => (string) ($topic['name'] ?? ''),
                'keyword_count' => (int) ($topic['keyword_count'] ?? 0),
                'article_count' => $articles,
                'coverage' => $topic['coverage'] ?? null,
                'status' => $topic['status'] ?? null,
                'tags' => array_values($tags),
            ];
        }
        if ($gapsOnly) {
            usort($rows, static fn (array $a, array $b): int => $b['keywords'] <=> $a['keywords']);
            usort($items, static fn (array $a, array $b): int => $b['keyword_count'] <=> $a['keyword_count']);
        }
        $shownTopics = count($topics);
        $answer = BusinessAnswer::make($key, $gapsOnly && $rows === [] ? BusinessAnswer::EMPTY : BusinessAnswer::OK, $gapsOnly ? 'Topic chưa có bài viết' : 'Topical Map', $service)
            ->line(sprintf('Topical Map có %d Topic, %d keyword đủ điều kiện, %d liên kết bài viết; %d Topic chưa có bài viết nào.',
                $topicCount, (int) ($summary['total_keywords'] ?? 0), (int) ($summary['total_articles'] ?? 0), $uncovered))
            ->summary([
                'topic_count' => $topicCount,
                'topics_read' => $shownTopics,
                'eligible_keywords' => (int) ($summary['total_keywords'] ?? 0),
                'article_links' => (int) ($summary['total_articles'] ?? 0),
                'topics_without_articles' => $uncovered,
            ])
            ->dataset($gapsOnly ? 'topic_gap_finding' : 'topic', $gapsOnly ? 'finding' : 'entity', $items);
        if ($rows !== []) {
            $answer->table($gapsOnly ? 'Topic chưa có bài (nhiều keyword trước)' : 'Topic', [
                'name' => 'Topic', 'keywords' => 'Keyword', 'articles' => 'Bài viết', 'coverage' => 'Độ phủ', 'status' => 'Trạng thái', 'tags' => 'Tag',
            ], $rows);
        }
        if ($topicCount > $shownTopics) {
            $answer->note(sprintf('Topical Map chỉ đọc %d/%d Topic đầu (giới hạn của read model); số Topic chưa có bài tính trên phần đã đọc.', $shownTopics, $topicCount));
        }
        if (($overview['source_updated_at'] ?? $summary['source_updated_at'] ?? null) !== null) {
            $answer->note('Dữ liệu Topic cập nhật lần cuối: '.(string) ($overview['source_updated_at'] ?? $summary['source_updated_at']).'.');
        }
        $answer->note('Topic chưa có bài là khoảng trống nội dung ứng viên; Agent không tạo bài, không gộp hay tách Topic.');

        return $answer->toResponse();
    }
}
