<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Business\Groups;

use Omnichannel\Addons\AgentRuntime\Business\BusinessCapability;
use Omnichannel\Addons\AgentRuntime\Business\Handlers\KeywordSemanticHandler;

final class KeywordSemanticCapabilities
{
    /** @return list<BusinessCapability> */
    public static function capabilities(): array
    {
        return [
            new BusinessCapability(
                'biz.keyword.quality',
                'Keyword quality review',
                'Keyword Quality scan summary: flag counts by code, coverage of the scan, exclusions.',
                'keywords',
                '/chất lượng (?:bộ |kho )?(?:từ khóa|từ khoá|keyword)|keyword quality|(?:từ khóa|keyword)(?: nào)? (?:kém chất lượng|bị gắn cờ|có cờ)/u',
                ['KW09'],
                [KeywordSemanticHandler::class, 'keywordQuality'],
            ),
            new BusinessCapability(
                'biz.keyword.clusters',
                'Keyword clusters',
                'Saved Keyword Groups: count, unassigned keywords, members per group.',
                'keywords',
                '/(?:nhóm|cụm|gom nhóm) (?:từ khóa|từ khoá|keyword)|keyword (?:cluster|group)s?\b|(?:từ khóa|từ khoá|keyword)s?(?: nào)? (?:chưa|không) (?:được )?(?:gán|thuộc|vào|có|nằm trong)(?: vào)? (?:nhóm|chủ đề|topic)|unassigned keywords?/u',
                ['KW03'],
                [KeywordSemanticHandler::class, 'keywordClusters'],
            ),
            new BusinessCapability(
                'biz.keyword.vocabulary',
                'Semantic vocabulary',
                'Vocabulary keywords closest to a focus keyword (editor semantic retrieval).',
                'keywords',
                '/từ vựng (?:ngữ nghĩa|semantic|liên quan)|semantic vocabulary|vocabulary (?:cho|for)/u',
                ['KW11'],
                [KeywordSemanticHandler::class, 'semanticVocabulary'],
            ),
        ];
    }
}
