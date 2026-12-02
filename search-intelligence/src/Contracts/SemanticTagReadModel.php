<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Contracts;

use Illuminate\Container\Attributes\Bind;
use Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\EloquentSemanticTagReadModel;

/**
 * Read side of confirmed Semantic Tags for discovery / targets (Task 2A). No writes.
 */
#[Bind(EloquentSemanticTagReadModel::class)]
interface SemanticTagReadModel
{
    /**
     * Confirmed tags containing any of the given keywords, scoped to site + language.
     *
     * @param  list<int>  $keywordIds
     * @return array<int, list<array{id: int, label: string, label_key: string}>> keyword_id => tags
     */
    public function tagsForKeywords(int $siteId, string $language, array $keywordIds): array;

    /**
     * @return array{id: int, site_id: int, language: string, label: string, label_key: string, keyword_ids: list<int>}|null
     */
    public function find(int $siteId, string $language, int $tagId): ?array;
}
