<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectSuggestionDecision;
use Omnichannel\Addons\ContentProjects\Models\SeoContentQuarantine;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentQuarantineService;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Illuminate\Support\Facades\DB;

/**
 * Suggestion decisions. Article Quarantine is delegated to the shared persistent ContentQuarantineService
 * (website + article, independent of Project / Plan). New-content fingerprints and accepted traces stay
 * project-scoped in seo_content_project_suggestion_decisions.
 */
final class SeoAuditSuggestionDecisionService
{
    public function __construct(private readonly ContentQuarantineService $quarantine = new ContentQuarantineService) {}

    /**
     * Article Quarantine is the shared persistent Content Planning Quarantine (website + article), independent of
     * the Project: the project argument is kept for the existing callers. Optional $siteId narrows the result.
     *
     * @return array<int, true> article_id => true
     */
    public function dismissedArticleIds(SeoProject $project, string $sourceType = SeoContentProjectSuggestionDecision::SOURCE_SEO_AUDIT, ?int $siteId = null): array
    {
        unset($project);
        if ($sourceType !== SeoContentProjectSuggestionDecision::SOURCE_SEO_AUDIT) {
            return [];
        }
        $q = SeoContentQuarantine::query()->where('object_type', SeoContentQuarantine::TYPE_ARTICLE);
        if ($siteId !== null && $siteId > 0) {
            $q->where('site_id', $siteId);
        }
        $ids = $q->pluck('object_id')->map(static fn (mixed $id): int => (int) $id)->filter(static fn (int $id): bool => $id > 0)->all();

        return array_fill_keys($ids, true);
    }

    /**
     * @param  list<int>  $articleIds
     * @return array{dismissed:int, restored:int}
     */
    public function dismissArticles(
        SeoProject $project,
        array $articleIds,
        ?int $actorId = null,
        string $sourceType = SeoContentProjectSuggestionDecision::SOURCE_SEO_AUDIT,
        ?int $siteId = null,
        ?string $reason = null,
    ): array {
        unset($sourceType);
        $articleIds = $this->normalizeArticleIds($articleIds);
        if ($articleIds === []) {
            return ['dismissed' => 0, 'restored' => 0];
        }

        $count = 0;
        // The article's own website is canonical; the given/project site is only a fallback for missing rows.
        $fallbackSite = $siteId !== null && $siteId > 0 ? $siteId : (int) ($project->site_id ?? 0);
        foreach ($this->articleSites($articleIds, $fallbackSite) as $site => $ids) {
            $count += $this->quarantine->quarantine(
                $site,
                SeoContentQuarantine::TYPE_ARTICLE,
                $ids,
                $reason ?? 'SEO Audit',
                $actorId,
                SeoContentQuarantine::SOURCE_SEO_AUDIT,
            )['quarantined'];
        }

        return ['dismissed' => $count, 'restored' => 0];
    }

    /**
     * @param  list<int>  $articleIds
     * @return array{dismissed:int, restored:int}
     */
    public function restoreArticles(
        SeoProject $project,
        array $articleIds,
        string $sourceType = SeoContentProjectSuggestionDecision::SOURCE_SEO_AUDIT,
    ): array {
        $articleIds = $this->normalizeArticleIds($articleIds);
        if ($articleIds === []) {
            return ['dismissed' => 0, 'restored' => 0];
        }

        $restored = (int) SeoContentQuarantine::query()
            ->where('object_type', SeoContentQuarantine::TYPE_ARTICLE)
            ->whereIn('object_id', $articleIds)
            ->delete();
        // Keep legacy project-scoped rows consistent so a code rollback does not resurrect restored articles.
        $this->legacyDismissed($sourceType)->whereIn('article_id', $articleIds)->delete();
        unset($project);

        return ['dismissed' => 0, 'restored' => $restored];
    }

    public function countDismissedForSite(
        SeoProject $project,
        int $siteId,
        string $sourceType = SeoContentProjectSuggestionDecision::SOURCE_SEO_AUDIT,
    ): int {
        unset($project, $sourceType);
        if ($siteId <= 0) {
            return 0;
        }

        return $this->quarantine->count($siteId, SeoContentQuarantine::TYPE_ARTICLE);
    }

    public function clearDismissedForSite(
        SeoProject $project,
        int $siteId,
        string $sourceType = SeoContentProjectSuggestionDecision::SOURCE_SEO_AUDIT,
    ): int {
        unset($project);
        if ($siteId <= 0) {
            return 0;
        }

        $cleared = (int) SeoContentQuarantine::query()
            ->where('site_id', $siteId)
            ->where('object_type', SeoContentQuarantine::TYPE_ARTICLE)
            ->delete();
        $this->legacyDismissed($sourceType)->where(static function ($query) use ($siteId): void {
            $query->where('site_id', $siteId)
                ->orWhere(static function ($legacy) use ($siteId): void {
                    $legacy->whereNull('site_id')
                        ->whereIn('article_id', SeoArticle::query()->select('id')->where('site_id', $siteId));
                });
        })->delete();

        return $cleared;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<SeoContentProjectSuggestionDecision>
     */
    private function legacyDismissed(string $sourceType): \Illuminate\Database\Eloquent\Builder
    {
        return SeoContentProjectSuggestionDecision::query()
            ->where('source_type', $sourceType)
            ->where('decision', SeoContentProjectSuggestionDecision::DECISION_DISMISSED)
            ->whereNotNull('article_id');
    }

    /**
     * @param  list<int>  $articleIds
     * @return array<int, list<int>> site_id => article ids
     */
    private function articleSites(array $articleIds, int $fallbackSite): array
    {
        $sites = SeoArticle::query()->whereIn('id', $articleIds)->pluck('site_id', 'id')->all();
        $out = [];
        foreach ($articleIds as $id) {
            $site = (int) ($sites[$id] ?? 0) ?: $fallbackSite;
            if ($site > 0) {
                $out[$site][] = $id;
            }
        }

        return $out;
    }

    public function markAccepted(
        SeoProject $project,
        int $articleId,
        ?int $actorId = null,
        string $sourceType = SeoContentProjectSuggestionDecision::SOURCE_SEO_AUDIT,
        ?array $meta = null,
        ?int $siteId = null,
    ): void {
        if ($articleId <= 0) {
            return;
        }

        $this->upsertDecision(
            $project,
            $sourceType,
            SeoContentProjectSuggestionDecision::articleSourceKey($articleId),
            SeoContentProjectSuggestionDecision::DECISION_ACCEPTED,
            $articleId,
            $actorId,
            $meta,
            $siteId,
        );
    }

    /**
     * @return array<string, true> fingerprint => true
     */
    public function dismissedFingerprints(
        SeoProject $project,
        string $sourceType = SeoContentProjectSuggestionDecision::SOURCE_AI_NEW_CONTENT,
    ): array {
        $keys = SeoContentProjectSuggestionDecision::query()
            ->where('project_id', (int) $project->getKey())
            ->where('source_type', $sourceType)
            ->where('decision', SeoContentProjectSuggestionDecision::DECISION_DISMISSED)
            ->pluck('source_key')
            ->all();

        $out = [];
        foreach ($keys as $key) {
            $key = (string) $key;
            if (! str_starts_with($key, 'fp:')) {
                continue;
            }
            $fp = substr($key, 3);
            if ($fp !== '') {
                $out[$fp] = true;
            }
        }

        return $out;
    }

    /**
     * @param  list<array{fingerprint: string, keyword?: string, title?: string}|string>  $fingerprints
     * @return array{dismissed:int, restored:int}
     */
    public function dismissFingerprints(
        SeoProject $project,
        array $fingerprints,
        ?int $actorId = null,
        string $sourceType = SeoContentProjectSuggestionDecision::SOURCE_AI_NEW_CONTENT,
    ): array {
        $rows = [];
        foreach ($fingerprints as $row) {
            if (is_string($row) && trim($row) !== '') {
                $rows[] = ['fingerprint' => trim($row)];
            } elseif (is_array($row) && trim((string) ($row['fingerprint'] ?? '')) !== '') {
                $rows[] = [
                    'fingerprint' => trim((string) $row['fingerprint']),
                    'keyword' => (string) ($row['keyword'] ?? ''),
                    'title' => (string) ($row['title'] ?? ''),
                ];
            }
        }
        if ($rows === []) {
            return ['dismissed' => 0, 'restored' => 0];
        }

        $count = 0;
        DB::connection('omi_seo_ai')->transaction(function () use ($project, $rows, $actorId, $sourceType, &$count): void {
            foreach ($rows as $row) {
                $fp = $row['fingerprint'];
                $this->upsertDecision(
                    $project,
                    $sourceType,
                    SeoContentProjectSuggestionDecision::fingerprintSourceKey($fp),
                    SeoContentProjectSuggestionDecision::DECISION_DISMISSED,
                    null,
                    $actorId,
                    [
                        'fingerprint' => $fp,
                        'keyword' => (string) ($row['keyword'] ?? ''),
                        'title' => (string) ($row['title'] ?? ''),
                    ],
                );
                $count++;
            }
        });

        return ['dismissed' => $count, 'restored' => 0];
    }

    /**
     * @param  list<string>  $fingerprints
     * @return array{dismissed:int, restored:int}
     */
    public function restoreFingerprints(
        SeoProject $project,
        array $fingerprints,
        string $sourceType = SeoContentProjectSuggestionDecision::SOURCE_AI_NEW_CONTENT,
    ): array {
        $keys = [];
        foreach ($fingerprints as $fp) {
            $fp = trim((string) $fp);
            if ($fp === '') {
                continue;
            }
            $keys[] = SeoContentProjectSuggestionDecision::fingerprintSourceKey($fp);
        }
        $keys = array_values(array_unique($keys));
        if ($keys === []) {
            return ['dismissed' => 0, 'restored' => 0];
        }

        $deleted = SeoContentProjectSuggestionDecision::query()
            ->where('project_id', (int) $project->getKey())
            ->where('source_type', $sourceType)
            ->where('decision', SeoContentProjectSuggestionDecision::DECISION_DISMISSED)
            ->whereIn('source_key', $keys)
            ->delete();

        return ['dismissed' => 0, 'restored' => (int) $deleted];
    }

    /**
     * @param  array<string, mixed>|null  $meta
     */
    private function upsertDecision(
        SeoProject $project,
        string $sourceType,
        string $sourceKey,
        string $decision,
        ?int $articleId,
        ?int $actorId,
        ?array $meta = null,
        ?int $siteId = null,
    ): void {
        $resolvedSiteId = $siteId !== null && $siteId > 0
            ? $siteId
            : ((int) ($project->site_id ?? 0) ?: null);

        SeoContentProjectSuggestionDecision::query()->updateOrCreate(
            [
                'project_id' => (int) $project->getKey(),
                'source_type' => $sourceType,
                'source_key' => $sourceKey,
            ],
            [
                'site_id' => $resolvedSiteId,
                'decision' => $decision,
                'article_id' => $articleId !== null && $articleId > 0 ? $articleId : null,
                'meta' => $meta,
                'created_by' => $actorId,
            ],
        );
    }

    /**
     * @param  list<int|string>  $articleIds
     * @return list<int>
     */
    private function normalizeArticleIds(array $articleIds): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $id): int => (int) $id,
            $articleIds,
        ), static fn (int $id): bool => $id > 0)));
    }
}
