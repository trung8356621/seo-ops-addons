<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\ExternalAgent;

use App\Api\ExternalAgent\Contracts\ExternalAgentManagerDataProvider;
use Illuminate\Database\Eloquent\Builder;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;

/**
 * SEO data for the Native Manager API. Read-only aggregates on the same base query as seo.data_read
 * (articles of the site, not trashed, optional data language), so totals agree with the dashboard.
 */
final class ExternalAgentManagerDataService implements ExternalAgentManagerDataProvider
{
    public function metrics(int $siteId, ?string $dataLanguage): array
    {
        $data = ['articles' => [], 'keywords' => []];
        $availability = [];

        try {
            $base = fn (): Builder => $this->articles($siteId, $dataLanguage);
            $with = (clone $base())->whereHas('seoProfile', static fn (Builder $q) => $q->where('internal_link_count', '>', 0))->count();
            $without = (clone $base())->whereHas('seoProfile', static fn (Builder $q) => $q->where('internal_link_count', '=', 0))->count();
            $unknown = (clone $base())->where(static function (Builder $q): void {
                $q->whereDoesntHave('seoProfile')
                    ->orWhereHas('seoProfile', static fn (Builder $p) => $p->whereNull('internal_link_count'));
            })->count();
            $data['articles'] = [
                'total' => $with + $without + $unknown,
                'with_internal_links' => $with,
                'without_internal_links' => $without,
                'internal_link_unknown' => $unknown,
            ];
            foreach (['articles.total', 'articles.with_internal_links', 'articles.without_internal_links', 'articles.internal_link_unknown'] as $k) {
                $availability[$k] = ['status' => 'ok'];
            }
        } catch (\Throwable) {
            foreach (['articles.total', 'articles.with_internal_links', 'articles.without_internal_links', 'articles.internal_link_unknown'] as $k) {
                $availability[$k] = ['status' => 'unavailable', 'reason' => 'Article profiles could not be read.'];
            }
        }

        // No canonical "keyword without topic" definition exists yet across Keyword Workspace and Topics:
        // report a gap instead of a guessed number.
        $availability['keywords.unassigned'] = ['status' => 'unavailable', 'reason' => 'No canonical keyword→topic assignment query yet (capability gap).'];

        return ['data' => $data, 'availability' => $availability];
    }

    public function checkTargets(int $siteId, array $targets): array
    {
        $out = [];
        $ids = ['article' => [], 'keyword' => []];
        foreach ($targets as $t) {
            $key = (string) ($t['id'] ?? '');
            $type = (string) ($t['type'] ?? '');
            if (preg_match('/^(article|keyword):([1-9]\d{0,18})$/', $key, $m) === 1 && $m[1] === $type) {
                $ids[$type][$key] = (int) $m[2];

                continue;
            }
            $out[$key] = ['status' => 'unchecked', 'reason' => 'unsupported target type '.$type];
        }

        foreach (['article' => SeoArticle::class, 'keyword' => Keyword::class] as $type => $model) {
            if ($ids[$type] === []) {
                continue;
            }
            try {
                $query = $model::query()->whereKey(array_values($ids[$type]));
                if ($type === 'article') {
                    $query->where('status', '!=', 'trash');
                }
                // Raw column: Keyword exposes a computed site_id accessor that reads other tables.
                $found = $query->toBase()->get(['id', 'site_id'])->keyBy('id');
            } catch (\Throwable) {
                foreach (array_keys($ids[$type]) as $key) {
                    $out[$key] = ['status' => 'unchecked', 'reason' => 'lookup failed'];
                }

                continue;
            }
            foreach ($ids[$type] as $key => $id) {
                $row = $found->get($id);
                $out[$key] = $row === null
                    ? ['status' => 'missing']
                    : ((int) $row->site_id === $siteId ? ['status' => 'ok'] : ['status' => 'outside_site']);
            }
        }

        return $out;
    }

    private function articles(int $siteId, ?string $dataLanguage): Builder
    {
        // Website articles only (D-96): drafts / unpublished Content Project work are not website inventory.
        $query = SeoArticle::query()->where('site_id', $siteId)->whereIn('status', SeoArticle::PUBLISHED_STATUSES);
        if ($dataLanguage !== null && $dataLanguage !== '' && $dataLanguage !== 'all') {
            $query->where('language', $dataLanguage);
        }

        return $query;
    }
}
