<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\PromptOwnership;

final class IndustryContextAuxiliaryPromptGuidance
{
    public const HEADING = 'Shared Auxiliary Topic Semantic Guidance:';

    public static function guidance(): string
    {
        return implode("\n", [
            self::HEADING,
            '',
            '`topic` is NOT:',
            '- article title',
            '- headline',
            '- content idea',
            '- proposed blog post title',
            '- publish-ready angle',
            '',
            '`topic` IS:',
            '- a stable canonical label for a reusable subject/concept area',
            '- concise noun phrase',
            '- reusable across many future articles and queries',
            '',
            'Normally keep `topic` concise, preferably about 2–8 words.',
            '',
            'Examples:',
            '',
            'Knowledge & Search:',
            '- Denier và mật độ sợi',
            '- Chống thấm PU/PVC',
            '- Mút EVA và chống sốc',
            '- Khóa kéo và phụ liệu chịu lực',
            '',
            'Lifestyle & Usage:',
            '- EDC hằng ngày',
            '- Balo trong phong cách streetwear',
            '- Balo đi làm',
            '- Balo du lịch cuối tuần',
            '- Phối balo với trang phục công sở',
            '',
            'Avoid publish-ready framing such as:',
            '- Cách...',
            '- Hướng dẫn...',
            '- Chiến lược...',
            '- Top...',
            '- Tại sao...',
            '- Nên...',
            '- Xây dựng...',
            '- numbered/listicle framing',
            '',
            'Do NOT ban those words mechanically if they are legitimately part of a concept.',
            'The rule is semantic: do not produce article-title style topics.',
            '',
            '`query_examples` is where natural search queries belong.',
            '`keywords` is where keyword phrases belong.',
        ]);
    }

    public const RELATION_HEADING = 'Shared Relation And Claim Guidance:';

    /** Applies to every branch: what may be merged, and what this knowledge may never claim. */
    public static function relationGuidance(): string
    {
        return implode("\n", [
            self::RELATION_HEADING,
            '- An alias is another name for the SAME concept (synonym or spelling variant). Do not list a different material, an added attribute, a parent or a child concept as an alias: give it its own entry when it matters.',
            '- Never merge concepts of a different nature because their names are close: recycled is not reusable, waterproof is not water-repellent, OEM is not ODM, GSM is not Denier, a printing method is not a material.',
            '- Industry knowledge lists what the industry sells, asks and searches. Include every reasonable content opportunity, also small-quantity, niche and marketplace segments; do not ask for confirmation of each one.',
            '- An opportunity is not a business capability. Never state that a specific business holds a certificate, capacity, price, minimum order or lead time.',
        ]);
    }

    public static function appliesTo(string $typeOrHook): bool
    {
        return in_array($typeOrHook, [
            'discovery',
            'industry.discovery.generate',
            'breakout',
            'industry.breakout.generate',
        ], true);
    }
}
