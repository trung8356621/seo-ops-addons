<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

use Omnichannel\Addons\SearchIntelligence\ApiEvidence\SerpEvidenceNormalizer;

/**
 * Backward-compatible entry point of the SERP evidence normalizer, which now lives in the shared API Evidence
 * layer (search-intelligence). Contract id and feature list are unchanged.
 */
final class MarketResearchSerpEvidence
{
    public const CONTRACT = SerpEvidenceNormalizer::CONTRACT;

    public const FEATURES = SerpEvidenceNormalizer::FEATURES;

    /**
     * @param  array<string, mixed>  $body  SerpApi response
     * @param  array<string, mixed>  $params  request parameters (no api key)
     * @return array<string, mixed>
     */
    public static function normalize(array $body, array $params, int $maxOrganic = 10): array
    {
        return SerpEvidenceNormalizer::normalize($body, $params, $maxOrganic);
    }
}
