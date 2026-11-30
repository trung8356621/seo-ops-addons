<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief;

use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentClusterAttributionValidator;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentSuggestionParser;

/**
 * Maps one Rewrite batch output → exactly one valid result per article_ref.
 * Reuses the shared parser + cluster_ref attribution validator; adds the Rewrite-only
 * "exactly one per ref" rule (Create allows several ideas per cluster).
 */
final class SeoAuditRewriteBriefResultMapper
{
    public const ERROR_MISSING = 'missing_result_for_article_ref';

    public const ERROR_DUPLICATE = 'multiple_results_for_article_ref';

    public const ERROR_INVALID = 'invalid_result_for_article_ref';

    public function __construct(
        private readonly NewContentSuggestionParser $parser = new NewContentSuggestionParser,
        private readonly NewContentClusterAttributionValidator $validator = new NewContentClusterAttributionValidator,
    ) {}

    /**
     * @param  list<string>  $allowedRefs
     * @return array{
     *   results: array<string, array<string, mixed>>,
     *   errors: array<string, string>,
     *   generated: int,
     *   invalid: int
     * }
     */
    public function map(mixed $value, array $allowedRefs): array
    {
        $allowedRefs = array_values(array_unique(array_filter(array_map('strval', $allowedRefs))));
        // Parse generously so an extra/duplicate row cannot silently push a valid row out.
        $parsed = $this->parser->parse($value, max(1, count($allowedRefs) * 2 + 5));

        $noteItems = array_map(
            static fn (string $ref): array => ['cluster_ref' => $ref, 'cluster_name_snapshot' => $ref, 'target_dna_count' => 1],
            $allowedRefs,
        );
        $gate = $this->validator->filter($parsed['candidates'], $noteItems);

        $byRef = [];
        foreach ($gate['accepted'] as $candidate) {
            $ref = (string) ($candidate['cluster_ref'] ?? '');
            if ($ref === '') {
                continue;
            }
            $byRef[$ref][] = $candidate;
        }

        $results = [];
        $errors = [];
        foreach ($allowedRefs as $ref) {
            $rows = $byRef[$ref] ?? [];
            if ($rows === []) {
                $errors[$ref] = self::ERROR_MISSING;

                continue;
            }
            if (count($rows) > 1) {
                $errors[$ref] = self::ERROR_DUPLICATE;

                continue;
            }
            $row = $rows[0];
            if (trim((string) ($row['keyword'] ?? '')) === ''
                || trim((string) ($row['title'] ?? '')) === ''
                || trim((string) ($row['description'] ?? '')) === ''
            ) {
                $errors[$ref] = self::ERROR_INVALID;

                continue;
            }
            $results[$ref] = $row;
        }

        return [
            'results' => $results,
            'errors' => $errors,
            'generated' => (int) $parsed['generated'],
            'invalid' => (int) $parsed['invalid'] + count($gate['rejected']),
        ];
    }
}
