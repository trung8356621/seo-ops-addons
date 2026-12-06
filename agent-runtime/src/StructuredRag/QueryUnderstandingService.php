<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\StructuredRag;

use Omnichannel\Addons\AgentRuntime\Routing\InputNormalizer;

final class QueryUnderstandingService
{
    /** @param list<array{role: string, content: string}> $history */
    public function understand(string $message, array $history = []): QueryUnderstanding
    {
        $text = mb_strtolower(trim($message));
        $contextText = $this->contextText($history);
        $usesHistory = $contextText !== '' && preg_match('/(?:vậy|nhóm nào|trước|ở trên|đó|này|vừa nói)/iu', $text) === 1;
        $effective = trim(($usesHistory ? $contextText.' ' : '').$text);
        $gscExcluded = preg_match('/(?:gsc|search console|clicks|impressions|ctr|vị trí trung bình)/iu', $effective) === 1;

        $siteObject = preg_match('/(?:website|site|trang|bài|article|nội dung|từ khóa|keyword|topic|chủ đề|kho|dữ liệu|audit|crawl|url|tài sản seo)/iu', $effective) === 1;
        $siteAction = preg_match('/(?<!\p{L})(?:đang|hiện có|có mặt|thuộc|gắn|liên kết|liệt kê|xuất|bao nhiêu|kiểm tra|cho tôi xem|tìm|mạnh nhất|ưu tiên|đánh giá|tình trạng)(?!\p{L})/iu', $effective) === 1;
        $definition = preg_match('/(?:là gì|nghĩa là gì|what is|giải thích|khác .{0,20} chỗ nào)/iu', $text) === 1;
        $isGeneralKnowledge = $definition && ! ($siteObject && $siteAction);

        $requirements = [];
        $entities = [];
        $parameters = [];
        $articleIntent = preg_match('/(?:bài viết|bài cũ|article|nội dung hiện có|kho nội dung|url|tài sản seo|\d+\s+bài\b)/iu', $effective) === 1;
        $articleQuality = preg_match('/(?:seo score|điểm seo|audit|on.?page|tối ưu bài|chất lượng|lỗi|điểm mạnh|điểm yếu|mạnh nhất|tài sản seo)/iu', $effective) === 1;
        $keywordIntent = preg_match('/(?:từ khóa|keyword|cụm từ khóa|truy vấn)/iu', $effective) === 1;
        $topicIntent = preg_match('/(?:topic|chủ đề|bao phủ|coverage|nội dung mới|phát triển nội dung|dna)/iu', $effective) === 1;
        $technicalIntent = preg_match('/(?:canonical|redirect|http status|trang lỗi|audit kỹ thuật|technical audit|crawl)/iu', $effective) === 1;
        $folded = InputNormalizer::fold($text);
        $contentCoverage = preg_match('/\b(?:nhom|cum|chu de|topics?|groups?|mang|linh vuc|content areas?)\b/u', $folded) === 1
            && preg_match('/\b(?:bai|bai viet|noi dung|articles?|posts?|content)\b/u', $folded) === 1
            && preg_match('/\b(?:thieu|chua du|khong du|chua co du|khong co du|not enough|do not have enough|does not have enough|insufficient|missing|lacks?|lacking|too few|needs? more)\b/u', $folded) === 1
            && preg_match('/\b(?:xóa|xoá|sửa|chỉnh sửa|cập nhật|thêm|tạo|đăng|publish|unpublish|delete|remove|edit|update|create|write)\b/u', $text) !== 1;

        if ($articleIntent) $requirements[] = 'articles';
        if ($articleQuality) $requirements[] = 'article_quality';
        if ($articleQuality && preg_match('/(?:mạnh nhất|điểm (?:seo )?cao nhất|highest.?scor)/iu', $text) === 1) {
            $parameters['highest_score'] = true;
        }
        if ($keywordIntent && preg_match('/(?:đang theo dõi|đang quản lý|kho|danh sách|liệt kê|có mặt|bao nhiêu|tổng số|số lượng|how many|keyword:)/iu', $effective) === 1) $requirements[] = 'keyword_inventory';
        if ($keywordIntent && ! in_array('keyword_inventory', $requirements, true)) $requirements[] = 'keyword_landscape';
        if ($topicIntent) $requirements[] = 'topic_coverage';
        if ($contentCoverage) {
            $requirements = array_values(array_filter($requirements, static fn (string $value): bool => ! in_array($value, ['articles', 'topic_coverage'], true)));
            $requirements[] = 'keyword_landscape';
        }
        $this->addWhen($requirements, 'internal_links', '/(?:internal link|liên kết nội bộ)/iu', $effective);
        $this->addWhen($requirements, 'external_links', '/(?:external link|liên kết ngoài|backlink)/iu', $effective);
        $this->addWhen($requirements, 'content_projects', '/(?:content project|dự án nội dung|kế hoạch nội dung|draft)/iu', $effective);
        $this->addWhen($requirements, 'site_knowledge', '/(?:tổng quan|thông tin website|website là gì)/iu', $effective);
        if ($technicalIntent) {
            $requirements = array_values(array_filter($requirements, static fn (string $value): bool => ! in_array($value, ['article_quality', 'articles'], true)));
            $requirements[] = 'technical_audit';
        }

        // Current message wins: a typed ref or a quoted entity in it replaces any entity carried by history.
        $currentEntity = preg_match('/\b(?:article|topic|keyword):[1-9]\d*\b/i', $text) === 1 || $this->quotedEntity($message) !== null;
        $entityText = $currentEntity ? $text : $effective;
        foreach (['article', 'topic', 'keyword'] as $type) {
            if (preg_match('/\b'.$type.':[1-9]\d*\b/i', $entityText, $match) === 1) {
                $ref = strtolower($match[0]);
                $parameters[$type.'_ref'] = $ref;
                $parameters['entity_type'] = $type;
                $entities[] = $ref;
            }
        }

        $isDatasetRequest = preg_match('/(?:liệt kê|xuất|danh sách).{0,30}\d{1,4}/iu', $text) === 1;
        $query = $this->quotedEntity($message);
        $explicitType = $query !== null ? $this->explicitEntityType($message, $query) : null;
        if ($query === null && ! $isDatasetRequest && preg_match('/(?:của bài|chi tiết bài)\s+/iu', $message) === 1) {
            $query = $this->namedEntity($message, 'article');
            $explicitType = $query !== null ? 'article' : null;
        }
        $trace = null;
        if ($query !== null && $entities === []) {
            // V2.5: an explicit type in the current message wins; otherwise the type is unknown and resolved by a
            // bounded lookup across keyword, topic and article sources (never defaulted from intent words).
            $parameters['entity_query'] = $query;
            if ($explicitType !== null) {
                $parameters['entity_type'] = $explicitType;
                $parameters['entity_type_source'] = 'explicit';
            } else {
                $parameters['entity_discovery'] = true;
                $parameters['entity_type_source'] = 'unknown';
            }
            if (preg_match('/(?:chứa|contains)/iu', $text) === 1) {
                $parameters['search_mode'] = preg_match('/(?:chính xác|exact)/iu', $text) === 1 ? 'exact_and_contains' : 'contains';
            }
            $trace = [
                'explicit_type' => $explicitType,
                'inferred_type' => $explicitType === null ? 'unknown' : null,
                'entity_query' => $query,
                'status' => 'pending_lookup',
            ];
        } elseif ($entities !== []) {
            $trace = [
                'explicit_type' => $parameters['entity_type'] ?? null,
                'inferred_type' => null,
                'search_mode' => 'typed_reference',
                'lookup_sources' => [],
                // V2.5.1 (R4-04): a typed reference is only a claim until its lookup answers; the pipeline sets the final status.
                'status' => 'pending_lookup',
                'selected' => ['ref' => $entities[count($entities) - 1], 'reason' => $currentEntity ? 'typed_reference_in_message' : 'typed_reference_from_history'],
            ];
        }

        if (preg_match('/(?:tối đa|top|lấy|liệt kê|xuất)\s*(\d{1,4})|\b(\d{1,4})\s+(?:dòng|bài|rows?)\b/iu', $text, $match) === 1) {
            $parameters['limit_max'] = max(1, min(250, (int) ($match[1] !== '' ? $match[1] : $match[2])));
        }
        [$publication, $publicationSource] = $this->publicationFilter($text);
        if ($publication === null && $usesHistory) {
            [$publication] = $this->publicationFilter($contextText);
            $publicationSource = $publication !== null ? 'history' : null;
        }
        if ($publication === 'all') {
            $parameters['status_scope'] = 'all';
            $parameters['status_source'] = $publicationSource;
        } elseif ($publication !== null) {
            $parameters['status'] = $publication;
            $parameters['status_source'] = $publicationSource;
        }
        if (preg_match('/(?:chỉ cần|mỗi bài chỉ cần).{0,60}(?:tiêu đề|title).{0,40}(?:url|mã bài|article id)/iu', $effective) === 1) $parameters['projection'] = 'article_identity';
        if (in_array('articles', $requirements, true)
            && (($parameters['limit_max'] ?? 0) > 50 || preg_match('/\bjsonl\b/iu', $text) === 1)) {
            $parameters['dataset_export'] = true;
        }

        $decisionLanguage = preg_match('/(?:nên|ưu tiên|so sánh|vì sao|nguyên nhân|cải thiện|tối ưu|phân tích|đề xuất|cơ hội|chiến lược|mạnh nhất|chọn|quyết định|còn thiếu)/iu', $effective) === 1;
        $requiresAnalysis = ! $isGeneralKnowledge && $decisionLanguage;
        if (($parameters['entity_discovery'] ?? false) === true && ! $isGeneralKnowledge) {
            // A quoted span of unknown type is a lookup in itself: it needs the bounded discovery sources.
            $requirements = array_values(array_unique([...$requirements, 'keyword_inventory', 'topic_coverage', 'articles']));
        }
        $requiresRetrieval = ! $isGeneralKnowledge && $requirements !== [];
        if ($gscExcluded && array_diff($requirements, ['site_knowledge']) === []) {
            $requirements = [];
            $requiresRetrieval = false;
        }

        // Relationship questions about an unquoted business subject: look for managed keywords mentioned verbatim.
        if (! isset($parameters['entity_query']) && $entities === [] && ! $isGeneralKnowledge
            && ($topicIntent || $keywordIntent)
            && preg_match('/(?:ghép|nối|phục vụ|gắn với|liên kết với|thuộc cụm|đặt hàng|báo giá|nhu cầu)/iu', $text) === 1) {
            $parameters['entity_mention_discovery'] = true;
            // V2.5.1 (R4-01): joining the subject to pages/articles needs the article source as well.
            if (! in_array('articles', $requirements, true)
                && preg_match('/(?<!\p{L})(?:bài|trang|pages?|articles?)(?!\p{L})/iu', $text) === 1) {
                $requirements[] = 'articles';
            }
        }

        $scope = $parameters['article_ref'] ?? $parameters['topic_ref'] ?? $parameters['keyword_ref'] ?? ($parameters['entity_type'] ?? null)
            ?? (($parameters['entity_discovery'] ?? false) ? 'entity' : null) ?? ($siteObject ? 'site' : 'module');
        $entityAware = isset($parameters['entity_type']) || ($parameters['entity_discovery'] ?? false) === true;
        $relationshipRequired = $entityAware && ($topicIntent || $keywordIntent) && ($articleIntent || preg_match('/(?:gắn|liên kết|thuộc)/iu', $effective) === 1);
        $depth = ($requiresAnalysis || $entityAware || count($requirements) > 1) ? 'evidence' : 'summary';
        $limitations = $gscExcluded ? ['gsc_excluded'] : [];

        return new QueryUnderstanding(
            $isGeneralKnowledge ? 'general_knowledge' : ($requiresAnalysis ? 'analysis' : ($entityAware ? 'entity_lookup' : (($parameters['dataset_export'] ?? false) ? 'dataset' : 'factual'))),
            $requiresRetrieval,
            $requiresAnalysis,
            (string) $scope,
            $depth,
            array_values(array_unique($requirements)),
            array_values(array_unique($entities)),
            $parameters,
            [
                'history_messages_used' => $usesHistory ? min(6, count($history)) : 0,
                'history_subject_applied' => $usesHistory,
                'entity_aware' => $entityAware,
                'relationship_required' => $relationshipRequired,
                'direct_response_eligible' => ! $requiresAnalysis && ! $relationshipRequired && ! $entityAware && ! ($parameters['dataset_export'] ?? false),
            ],
            $limitations,
            $trace ?? [],
        );
    }

    /**
     * Explicit entity type for a quoted span: a type word right before the span, or the named source
     * ("kho từ khóa") in the current message. Returns null when the message does not say.
     */
    private function explicitEntityType(string $message, string $span): ?string
    {
        $lower = mb_strtolower($message);
        $position = mb_strpos($lower, mb_strtolower($span));
        $before = $position === false ? '' : mb_substr($lower, max(0, $position - 32), min(32, $position));
        $before = rtrim($before, " \t“\"'(");
        if (preg_match('/(?:từ khóa|từ khoá|keyword|cụm từ khóa|cụm keyword)$/u', $before) === 1) return 'keyword';
        if (preg_match('/(?:chủ đề|topic|cụm chủ đề)$/u', $before) === 1) return 'topic';
        if (preg_match('/(?:bài viết|bài|article|trang)$/u', $before) === 1) return 'article';
        if (preg_match('/(?:kho (?:từ khóa|từ khoá|keyword)|keyword inventory)/u', $lower) === 1) return 'keyword';

        return null;
    }

    /**
     * Explicit publication filter in one text: published, draft, all statuses, or none.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function publicationFilter(string $text): array
    {
        if (preg_match('/(?:(?:mọi|tất cả|toàn bộ|bất kỳ) trạng thái|kể cả (?:bài )?nháp|bao gồm (?:cả )?(?:bài )?nháp|cả (?:bài )?nháp lẫn|all statuses|any status)/iu', $text) === 1) {
            return ['all', 'explicit'];
        }
        if (preg_match('/(?:bỏ|loại|trừ|không tính|không lấy|ngoại trừ)[^.;?!]{0,40}(?:nháp|draft)/iu', $text) === 1) {
            return ['published', 'explicit_excludes_drafts'];
        }
        if (preg_match('/(?:bài nháp|bản nháp|\bnháp\b|\bdrafts?\b|chưa xuất bản|chưa đăng)/iu', $text) === 1) {
            return ['draft', 'explicit'];
        }
        if (preg_match('/(?:đã xuất bản|đã đăng|xuất bản|\bpublished\b|đang public)/iu', $text) === 1) {
            return ['published', 'explicit'];
        }

        return [null, null];
    }

    /** @param list<string> $requirements */
    private function addWhen(array &$requirements, string $requirement, string $pattern, string $text): void
    {
        if (preg_match($pattern, $text) === 1) $requirements[] = $requirement;
    }

    private function quotedEntity(string $message): ?string
    {
        if (preg_match('/[“"]([^”"]{2,160})[”"]/u', $message, $match) !== 1) return null;
        $value = trim($match[1]);
        return $value === '' ? null : $value;
    }

    private function namedEntity(string $message, ?string $type): ?string
    {
        $prefix = match ($type) {
            'topic' => '(?:topic|chủ đề)',
            'keyword' => '(?:keyword|từ khóa)',
            'article' => '(?:article|bài viết|bài)',
            default => null,
        };
        if ($prefix === null || preg_match('/'.$prefix.'\s+([^,.?!()]{3,160})/iu', $message, $match) !== 1) return null;
        $value = trim(preg_replace('/\s+(?:có|đang|thuộc|trong|và|tôi muốn).*$/iu', '', $match[1]) ?? $match[1]);
        return $value === '' ? null : $value;
    }

    /** @param list<array{role: string, content: string}> $history */
    private function contextText(array $history): string
    {
        $parts = [];
        foreach (array_slice($history, -6) as $item) {
            if (! is_array($item) || ! in_array(($item['role'] ?? ''), ['user', 'assistant'], true)) continue;
            $content = trim((string) ($item['content'] ?? ''));
            if ($content !== '') $parts[] = mb_substr($content, 0, 500);
        }
        return mb_strtolower(implode(' ', $parts));
    }
}
