<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SiteSync\Services\Reconciliation;

use Omnichannel\Addons\SiteSync\Models\SeoSiteSyncBatch;
use Omnichannel\Addons\AiPrompt\Services\SiteDomainPromptContextService;
use Omnichannel\Addons\Content\Support\NativeContentTypeMapper;
use Omnichannel\Addons\SiteSync\Services\Contracts\SiteSyncBatchData;
use Omnichannel\Addons\SiteSync\Services\Contracts\SiteSyncSchema;
use Omnichannel\Addons\WordPress\Services\SyncDomainContentService;
use App\Models\Site;

/**
 * Applies a staged batch into SeoArticle / LinkCatalog / Keywords / Scores / Profile suggests.
 * Normal path never parses HTML.
 */
final class SiteSyncBatchReconciler
{
    public const META_PROFILE_SUGGEST = 'seo_domain_profile_suggest';

    public function __construct(
        private readonly SyncDomainContentService $articleImport,
        private readonly SiteLinkCatalogReconciler $links,
        private readonly ProviderKeywordReconciler $keywords,
        private readonly ArticleScoreSourceReconciler $scores,
        private readonly SiteDomainPromptContextService $promptContext,
    ) {}

    /**
     * Profile / contacts suggest only — does not mark content batches applied.
     *
     * @param  array<string, mixed>|null  $profile
     * @param  list<array<string, mixed>>  $contacts
     */
    public function applyProfileSuggestOnly(Site $site, ?array $profile, array $contacts = []): void
    {
        $this->suggestProfile($site, $profile, $contacts);
    }

    /**
     * @return array<string, int>
     */
    public function apply(Site $site, SeoSiteSyncBatch $batch): array
    {
        if ($batch->applied_at !== null) {
            $identityBackfilled = 0;
            if ($batch->mode === SiteSyncSchema::MODE_FORCE_FULL) {
                $identityBackfilled = $this->articleImport->backfillWpPostTypeMetaFromBatchPayload(
                    $site,
                    $batch->decodedPayload(),
                );
            }

            return [
                'articles' => 0,
                'links' => 0,
                'provider_keywords' => 0,
                'scores' => 0,
                'idempotent_skip' => 1,
                'wp_post_type_backfilled' => $identityBackfilled,
            ];
        }

        $data = SiteSyncBatchData::fromArray($batch->decodedPayload());
        $forceOverwrite = $batch->mode === SiteSyncSchema::MODE_FORCE_FULL;
        $articleCounts = $this->articleImport->importItems($site, $data->articles, $forceOverwrite);
        $linkCounts = $this->links->reconcileWordPressLinks($site, $data->links);
        $keywordCounts = $this->keywords->reconcile($site, $data->providerKeywords);
        $scoreCounts = $this->scores->reconcile($site, $data->scores);
        $this->suggestProfile($site, $data->profile, $data->contactsSuggest);

        $batch->forceFill(['applied_at' => now()])->save();

        $articlesSynced = (int) ($articleCounts['article'] ?? 0)
            + (int) ($articleCounts['product'] ?? 0)
            + (int) ($articleCounts['category'] ?? 0)
            + (int) ($articleCounts['product_category'] ?? 0);
        $fetched = count($data->articles);
        $updated = min($articlesSynced, $fetched);
        $unchanged = max(0, $fetched - $updated);

        return [
            'articles' => $articlesSynced,
            'created' => (int) ($articleCounts['created'] ?? 0),
            'updated' => $updated,
            'unchanged' => $unchanged,
            'failed' => (int) ($articleCounts['failed'] ?? 0),
            'urls_synced' => $linkCounts['upserted'],
            'provider_keywords' => $keywordCounts['provider_updated'],
            'skipped_manual_keywords' => $keywordCounts['skipped_manual'],
            'scores' => $scoreCounts['upserted'],
            'idempotent_skip' => 0,
        ];
    }

    /**
     * Compat path: articles already imported by legacy; only enrich catalog/keywords/scores.
     *
     * @return array<string, int>
     */
    public function applyLinksKeywordsScoresOnly(Site $site, SeoSiteSyncBatch $batch): array
    {
        $data = SiteSyncBatchData::fromArray($batch->decodedPayload());
        $linkCounts = $this->links->reconcileWordPressLinks($site, $data->links);
        $keywordCounts = $this->keywords->reconcile($site, $data->providerKeywords);
        $scoreCounts = $this->scores->reconcile($site, $data->scores);

        if ($batch->applied_at === null) {
            $batch->forceFill(['applied_at' => now()])->save();
        }

        return [
            'urls_synced' => $linkCounts['upserted'],
            'provider_keywords' => $keywordCounts['provider_updated'],
            'scores' => $scoreCounts['upserted'],
        ];
    }

    /**
     * Connector-owned native type → content_type map (WordPress Settings).
     *
     * @param  array<string, mixed>|null  $profile
     */
    private function storeNativeContentTypeMap(Site $site, ?array $profile): void
    {
        $map = is_array($profile) && is_array($profile['content_type_map'] ?? null)
            ? $profile['content_type_map']
            : [];

        if ($map === []) {
            return;
        }

        NativeContentTypeMapper::putSiteMap($site, $map);
    }

    /**
     * Auto-fill empty manual fields; otherwise store Suggest Update only (never overwrite manual).
     *
     * @param  array<string, mixed>|null  $profile
     * @param  list<array<string, mixed>>  $contacts
     */
    private function suggestProfile(Site $site, ?array $profile, array $contacts): void
    {
        if ($profile === null && $contacts === []) {
            return;
        }

        $this->storeNativeContentTypeMap($site, $profile);

        $current = $this->promptContext->getRawPayloadForSite($site);
        $suggest = [];
        $fill = [];

        if (is_array($profile)) {
            foreach (['tone', 'short_description', 'cta_intro'] as $field) {
                $incoming = trim((string) ($profile[$field] ?? ''));
                $existing = trim((string) ($current[$field] ?? ''));
                if ($incoming === '') {
                    continue;
                }
                if ($existing === '') {
                    $fill[$field] = $incoming;
                } elseif ($existing !== $incoming) {
                    $suggest[$field] = $incoming;
                }
            }
        }

        // Contacts already set for the site are the manual ones: WordPress values are filled in only when there are none.
        foreach ($contacts as $contact) {
            $type = (string) ($contact['type'] ?? '');
            $value = trim((string) ($contact['value'] ?? ''));
            if ($value === '' || ! in_array($type, ['phone', 'email'], true)) {
                continue;
            }
            $list = $type.'s';
            if (in_array($value, array_column([...$current[$list], ...($fill[$list] ?? [])], 'value'), true)) {
                continue;
            }
            if ($current[$list] === [] && count($fill[$list] ?? []) < 3) {
                $fill[$list][] = ['value' => $value];
            } else {
                $suggest['contacts'][] = ['type' => $type, 'value' => $value];
            }
        }

        if ($fill !== []) {
            $this->promptContext->saveForSite($site, $fill); // only what changed; the other fields stay as stored
        }

        $site->metas()->updateOrCreate(
            ['meta_key' => self::META_PROFILE_SUGGEST],
            ['meta_value' => json_encode($suggest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}'],
        );
    }
}
