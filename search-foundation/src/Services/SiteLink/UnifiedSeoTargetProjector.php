<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchFoundation\Services\SiteLink;

use Omnichannel\Addons\Seo\Support\SeoSuggestionUrlNormalizer;

/**
 * Read-model projection: unify verified product_cat + Domain Link List + Important Pages
 * into unique SEO Targets for Agent Context (no Owner storage mutation, no Keyword merge).
 *
 * Dedup identity: verified taxonomy/term_id when present, else normalized URL.
 * Same name alone never merges. Different URLs never merge without shared verified identity.
 */
final class UnifiedSeoTargetProjector
{
    public const SOURCE_PRODUCT_CAT = 'verified_product_cat';

    public const SOURCE_DOMAIN_LINK = 'domain_link_list';

    public const SOURCE_IMPORTANT = 'important_pages';

    /**
     * @param  list<array<string, mixed>>  $productCats
     * @param  list<array<string, mixed>>  $domainLinks
     * @param  list<array<string, mixed>>  $importantPages
     * @return array{
     *   targets: list<array<string, mixed>>,
     *   stats: array<string, mixed>,
     *   domain_links_annotated: list<array<string, mixed>>,
     *   important_pages_annotated: list<array<string, mixed>>
     * }
     */
    public function project(array $productCats, array $domainLinks, array $importantPages): array
    {
        /** @var array<string, array<string, mixed>> $byId */
        $byId = [];
        /** @var array<string, string> $urlIndex normalized_url => target id */
        $urlIndex = [];
        /** @var array<string, string> $termIndex product_cat:term_id => target id */
        $termIndex = [];

        $overlapDomainWithCat = 0;
        $overlapImportantWithCat = 0;
        $overlapImportantWithDomain = 0;
        $multiLabelSameUrl = 0;
        $domainUrlBuckets = [];

        foreach ($productCats as $row) {
            if (! is_array($row)) {
                continue;
            }
            $termId = (int) ($row['term_id'] ?? 0);
            $url = trim((string) ($row['url'] ?? $row['link'] ?? ''));
            $norm = $url !== '' ? SeoSuggestionUrlNormalizer::normalize($url) : '';
            $id = $termId > 0 ? 'product_cat:'.$termId : ($norm !== '' ? 'url:'.substr(sha1($norm), 0, 12) : null);
            if ($id === null) {
                continue;
            }
            $target = [
                'id' => $id,
                'kind' => 'product_cat',
                'name' => trim((string) ($row['name'] ?? $row['keyword'] ?? $row['title'] ?? '')),
                'url' => $url !== '' ? $url : null,
                'normalized_url' => $norm !== '' ? $norm : null,
                'taxonomy' => 'product_cat',
                'term_id' => $termId > 0 ? $termId : null,
                'parent_term_id' => array_key_exists('parent_term_id', $row) ? (int) $row['parent_term_id'] : null,
                'depth' => array_key_exists('depth', $row) ? (int) $row['depth'] : null,
                'focus_keyword' => $row['focus_keyword'] ?? null,
                'article_ref' => $row['article_ref'] ?? null,
                'topic' => $row['topic'] ?? null,
                'aliases' => [],
                'sources' => [self::SOURCE_PRODUCT_CAT],
                'source_provenance' => [
                    ['source' => self::SOURCE_PRODUCT_CAT, 'term_id' => $termId > 0 ? $termId : null],
                ],
            ];
            $byId[$id] = $target;
            if ($termId > 0) {
                $termIndex['product_cat:'.$termId] = $id;
            }
            if ($norm !== '') {
                $urlIndex[$norm] = $id;
            }
        }

        $annotatedDomain = [];
        foreach ($domainLinks as $row) {
            if (! is_array($row)) {
                continue;
            }
            $label = trim((string) ($row['keyword'] ?? $row['title'] ?? $row['name'] ?? ''));
            $url = trim((string) ($row['link'] ?? $row['url'] ?? ''));
            if ($label === '' && $url === '') {
                continue;
            }
            $norm = $url !== '' ? SeoSuggestionUrlNormalizer::normalize($url) : '';
            if ($norm !== '') {
                $domainUrlBuckets[$norm] = ($domainUrlBuckets[$norm] ?? 0) + 1;
            }

            $matchedId = null;
            if ($norm !== '' && isset($urlIndex[$norm])) {
                $matchedId = $urlIndex[$norm];
            }

            if ($matchedId !== null) {
                $overlapDomainWithCat++;
                $byId[$matchedId]['aliases'][] = [
                    'label' => $label !== '' ? $label : null,
                    'url' => $url !== '' ? $url : null,
                    'source' => self::SOURCE_DOMAIN_LINK,
                ];
                if (! in_array(self::SOURCE_DOMAIN_LINK, $byId[$matchedId]['sources'], true)) {
                    $byId[$matchedId]['sources'][] = self::SOURCE_DOMAIN_LINK;
                }
                $byId[$matchedId]['source_provenance'][] = [
                    'source' => self::SOURCE_DOMAIN_LINK,
                    'label' => $label !== '' ? $label : null,
                ];
                // Prefer official product_cat name; keep link label as alias only.
                $annotatedDomain[] = [
                    'keyword' => $label !== '' ? $label : null,
                    'link' => $url !== '' ? $url : null,
                    'source' => SiteLinkPolicyResolver::SOURCE_DOMAIN_LINK_LIST,
                    'target_ref' => $matchedId,
                    'duplicate_of' => $matchedId,
                    'role' => 'alias',
                ];
                continue;
            }

            // Standalone domain link (or merge labels that share the same URL).
            $id = $norm !== '' ? ('domain_link:'.substr(sha1($norm), 0, 12)) : ('domain_link_label:'.substr(sha1(mb_strtolower($label)), 0, 12));
            if (isset($byId[$id])) {
                if ($label !== '') {
                    $byId[$id]['aliases'][] = [
                        'label' => $label,
                        'url' => $url !== '' ? $url : null,
                        'source' => self::SOURCE_DOMAIN_LINK,
                    ];
                }
            } else {
                $byId[$id] = [
                    'id' => $id,
                    'kind' => 'domain_link',
                    'name' => $label !== '' ? $label : ($url !== '' ? $url : $id),
                    'url' => $url !== '' ? $url : null,
                    'normalized_url' => $norm !== '' ? $norm : null,
                    'taxonomy' => null,
                    'term_id' => null,
                    'parent_term_id' => null,
                    'depth' => null,
                    'focus_keyword' => null,
                    'article_ref' => null,
                    'topic' => null,
                    'aliases' => [],
                    'sources' => [self::SOURCE_DOMAIN_LINK],
                    'source_provenance' => [
                        ['source' => self::SOURCE_DOMAIN_LINK, 'label' => $label !== '' ? $label : null],
                    ],
                ];
                if ($norm !== '') {
                    $urlIndex[$norm] = $id;
                }
            }
            $annotatedDomain[] = [
                'keyword' => $label !== '' ? $label : null,
                'link' => $url !== '' ? $url : null,
                'source' => SiteLinkPolicyResolver::SOURCE_DOMAIN_LINK_LIST,
                'target_ref' => $id,
                'duplicate_of' => null,
                'role' => 'primary',
            ];
        }

        foreach ($domainUrlBuckets as $count) {
            if ($count > 1) {
                $multiLabelSameUrl += $count - 1;
            }
        }

        $annotatedImportant = [];
        foreach ($importantPages as $row) {
            if (! is_array($row)) {
                continue;
            }
            $title = trim((string) ($row['title'] ?? $row['name'] ?? $row['keyword'] ?? ''));
            $url = trim((string) ($row['url'] ?? $row['link'] ?? ''));
            $termId = isset($row['term_id']) ? (int) $row['term_id'] : 0;
            $norm = $url !== '' ? SeoSuggestionUrlNormalizer::normalize($url) : '';

            $matchedId = null;
            if ($termId > 0 && isset($termIndex['product_cat:'.$termId])) {
                $matchedId = $termIndex['product_cat:'.$termId];
            } elseif ($norm !== '' && isset($urlIndex[$norm])) {
                $matchedId = $urlIndex[$norm];
            }

            if ($matchedId !== null) {
                $kind = $byId[$matchedId]['kind'] ?? '';
                if ($kind === 'product_cat') {
                    $overlapImportantWithCat++;
                } elseif ($kind === 'domain_link') {
                    $overlapImportantWithDomain++;
                }
                if (! in_array(self::SOURCE_IMPORTANT, $byId[$matchedId]['sources'], true)) {
                    $byId[$matchedId]['sources'][] = self::SOURCE_IMPORTANT;
                }
                $byId[$matchedId]['source_provenance'][] = [
                    'source' => self::SOURCE_IMPORTANT,
                    'title' => $title !== '' ? $title : null,
                    'term_id' => $termId > 0 ? $termId : null,
                ];
                if ($title !== '' && $title !== ($byId[$matchedId]['name'] ?? '')) {
                    $byId[$matchedId]['aliases'][] = [
                        'label' => $title,
                        'url' => $url !== '' ? $url : null,
                        'source' => self::SOURCE_IMPORTANT,
                    ];
                }
                $annotatedImportant[] = array_merge($row, [
                    'target_ref' => $matchedId,
                    'duplicate_of' => $matchedId,
                    'role' => 'reference',
                ]);
                continue;
            }

            $id = $termId > 0
                ? 'important:'.$termId
                : ($norm !== '' ? 'important_url:'.substr(sha1($norm), 0, 12) : 'important_title:'.substr(sha1(mb_strtolower($title)), 0, 12));
            if (! isset($byId[$id])) {
                $byId[$id] = [
                    'id' => $id,
                    'kind' => 'important_page',
                    'name' => $title !== '' ? $title : ($url !== '' ? $url : $id),
                    'url' => $url !== '' ? $url : null,
                    'normalized_url' => $norm !== '' ? $norm : null,
                    'taxonomy' => isset($row['taxonomy']) ? (string) $row['taxonomy'] : null,
                    'term_id' => $termId > 0 ? $termId : null,
                    'parent_term_id' => array_key_exists('parent_term_id', $row) ? (int) $row['parent_term_id'] : null,
                    'depth' => null,
                    'focus_keyword' => $row['keyword'] ?? null,
                    'article_ref' => null,
                    'topic' => null,
                    'aliases' => [],
                    'sources' => [self::SOURCE_IMPORTANT],
                    'source_provenance' => [
                        ['source' => self::SOURCE_IMPORTANT, 'title' => $title !== '' ? $title : null],
                    ],
                ];
                if ($norm !== '') {
                    $urlIndex[$norm] = $id;
                }
                if ($termId > 0) {
                    $termIndex['product_cat:'.$termId] = $id;
                }
            }
            $annotatedImportant[] = array_merge($row, [
                'target_ref' => $id,
                'duplicate_of' => null,
                'role' => 'primary',
            ]);
        }

        $targets = array_values($byId);
        $stats = [
            'product_cat_source_count' => count($productCats),
            'domain_link_source_count' => count($domainLinks),
            'important_page_source_count' => count($importantPages),
            'overlap_domain_link_with_product_cat' => $overlapDomainWithCat,
            'overlap_important_with_product_cat' => $overlapImportantWithCat,
            'overlap_important_with_domain_link' => $overlapImportantWithDomain,
            'domain_link_extra_labels_same_url' => $multiLabelSameUrl,
            'duplicate_source_rows' => $overlapDomainWithCat + $overlapImportantWithCat + $overlapImportantWithDomain + $multiLabelSameUrl,
            'unique_seo_targets' => count($targets),
            'note' => 'Deduped by verified term_id / normalized URL only. Aliases are labels, not Keyword synonyms. Same name ≠ same target.',
        ];

        return [
            'targets' => $targets,
            'stats' => $stats,
            'domain_links_annotated' => $annotatedDomain,
            'important_pages_annotated' => $annotatedImportant,
        ];
    }
}
