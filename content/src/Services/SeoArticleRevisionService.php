<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services;


use Omnichannel\Addons\Seo\Services\SeoAnalyzerService;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoArticleRevision;
use Omnichannel\Addons\Content\Services\ArticleEditor\ArticleEditorSessionService;
use Illuminate\Support\Collection;
use Omnichannel\Addons\WordPress\Services\WordPressArticleContentService;

final class SeoArticleRevisionService
{
    private const MAX_REVISIONS_PER_ARTICLE = 15;

    /** seo_meta.conflict_backup: unsaved local draft kept as a backup, NOT applied to the article. */
    public const CONFLICT_LOCAL_BACKUP = 'local_draft_unapplied';

    /** seo_meta.conflict_backup: server version backed up before the local draft replaced it. */
    public const CONFLICT_SERVER_BACKUP = 'server_before_local';

    public const CONFLICT_CHOICE_LOCAL = 'local';

    public const CONFLICT_CHOICE_SERVER = 'server';

    public function __construct(
        private readonly WordPressArticleContentService $wordPressContent,
    ) {}

    /**
     * @param  array<string, mixed>  $seoMeta
     */
    /**
     * @param  array<string, mixed>  $seoMeta
     * @param  bool  $force  true = luôn snapshot (pipeline rollback), bỏ qua rule WP-owned history
     */
    public function captureAfterSave(
        SeoArticle $article,
        string $title,
        string $content,
        array $seoMeta,
        ?int $userId = null,
        bool $force = false,
    ): ?SeoArticleRevision {
        // Sau khi bài đã có trên WordPress: lịch sử chỉnh sửa do WP Revision quản lý.
        // Pipeline rerun / AI History Apply baseline vẫn force snapshot tạm để rollback.
        if (! $force && (int) ($article->wordpressLink?->wp_post_id ?? 0) > 0) {
            return null;
        }

        $revision = SeoArticleRevision::query()->create([
            'article_id' => (int) $article->id,
            'user_id' => $userId,
            'title' => $title !== '' ? $title : null,
            'content' => $content !== '' ? $content : null,
            'seo_meta' => $seoMeta !== [] ? $seoMeta : null,
        ]);

        $this->pruneOldRevisions((int) $article->id);

        return $revision;
    }

    /**
     * Before AI History Apply overwrites editor draft: ensure current saved body is
     * recoverable via Version History. Dedupes by content hash — duplicate Apply
     * of the same PromptResult does not create extra baselines.
     *
     * Uses force=true so WP-linked articles (normally WP-revision-owned) still get
     * a local baseline for Restore. Does not write articles.body.
     *
     * @param  array<string, mixed>  $seoMeta
     */
    public function ensureBaselineBeforeAiApply(
        SeoArticle $article,
        string $currentBody,
        string $title = '',
        array $seoMeta = [],
        ?int $userId = null,
    ): ?SeoArticleRevision {
        $currentBody = trim($currentBody);
        if ($currentBody === '') {
            return null;
        }

        if ($this->hasRevisionWithContent($article, $currentBody)) {
            return null;
        }

        $meta = array_merge($this->storedSeoText($article), $seoMeta, [
            'ai_apply_baseline' => true,
            'document_version' => max(1, (int) ($article->document_version ?? 1)),
        ]);

        return $this->captureAfterSave(
            $article,
            $title !== '' ? $title : trim((string) ($article->title ?? '')),
            $currentBody,
            $meta,
            $userId,
            force: true,
        );
    }

    public function hasRevisionWithContent(SeoArticle $article, string $content): bool
    {
        $content = trim($content);
        if ($content === '') {
            return false;
        }

        $fingerprint = hash('sha256', $content);
        $rows = SeoArticleRevision::query()
            ->where('article_id', (int) $article->id)
            ->orderByDesc('id')
            ->limit(self::MAX_REVISIONS_PER_ARTICLE)
            ->get(['id', 'content']);

        foreach ($rows as $row) {
            if (hash('sha256', trim((string) ($row->content ?? ''))) === $fingerprint) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return Collection<int, SeoArticleRevision>
     */
    public function listForArticle(int $articleId): Collection
    {
        return SeoArticleRevision::query()
            ->with('user:id,name')
            ->where('article_id', $articleId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    public function findForArticle(int $articleId, int $revisionId): ?SeoArticleRevision
    {
        return SeoArticleRevision::query()
            ->where('article_id', $articleId)
            ->whereKey($revisionId)
            ->first();
    }

    public function countForArticle(int $articleId): int
    {
        return (int) SeoArticleRevision::query()
            ->where('article_id', $articleId)
            ->count();
    }

    public function clearAllForArticle(int $articleId): int
    {
        return SeoArticleRevision::query()
            ->where('article_id', $articleId)
            ->delete();
    }

    public function restoreRevisionToArticle(SeoArticle $article, SeoArticleRevision $revision): SeoArticle
    {
        app(ArticleEditorSessionService::class)
            ->assertNoActiveEditorSession($article, 'revision_restore');

        app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->ensureCurrent($article, 'revision_restore');
        $seoMeta = is_array($revision->seo_meta) ? $revision->seo_meta : [];
        $title = trim((string) ($revision->title ?? ''));
        $content = (string) ($revision->content ?? '');

        $updates = [
            'title' => $title !== '' ? $title : $article->title,
            'body' => $content !== '' ? $content : null,
        ];

        if (is_array($seoMeta['editor_document'] ?? null)) {
            $updates['editor_document'] = $seoMeta['editor_document'];
            $updates['editor_document_schema_version'] = (int) ($seoMeta['editor_document_schema_version'] ?? 1);
            $updates['editor_document_hash'] = (string) ($seoMeta['editor_document_hash'] ?? '');
            $updates['editor_document_status'] = \Omnichannel\Addons\Content\Services\ArticleEditor\Document\ArticleEditorDocumentSchema::STATUS_CURRENT;
            $updates['editor_document_updated_at'] = now();
        } else {
            // Legacy revision: body restored → mark JSON stale for re-ingest.
            try {
                app(\Omnichannel\Addons\Content\Services\ArticleEditor\Document\ArticleEditorDocumentWriter::class)
                    ->invalidateForLegacyBodyWrite($article, 'revision_restore_html_only');
                if ($article->isDirty('editor_document_status')) {
                    $updates['editor_document_status'] = $article->editor_document_status;
                }
            } catch (\Throwable) {
                // best-effort
            }
        }

        if (array_key_exists('seo_score', $seoMeta) && $seoMeta['seo_score'] !== null) {
            $updates['seo_score'] = (float) $seoMeta['seo_score'];
        }

        $article->update($updates);
        $this->persistSeoMetaFromRevision($article, $seoMeta);
        app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->record($article, \Omnichannel\Addons\Content\Models\SeoArticleRelease::RESTORE, (int) (auth()->id() ?? 0) ?: null, ['channel' => 'revision_restore', 'revision_id' => (int) $revision->id]);

        return $article->fresh();
    }

    /**
     * Edit conflict resolution (Article Revisions conflict mode). Never merges, never publishes.
     *
     * Under the article write lock + row lock, re-checks document_version against the version the
     * user compared (no silent overwrite when the server moved meanwhile), then:
     * - local:  backup current server version → store local draft → restore it via the regular
     *           revision restore path (article gets a new document_version);
     * - server: store the local draft as an unapplied backup; article untouched.
     * Either way the version that was not chosen stays restorable from Article Revisions.
     *
     * @param  array{title?: string|null, slug?: string|null, content?: string|null, saved_at?: string|null, base_document_version?: int|null}  $local
     * @return array{choice: string, document_version: int, local_revision_id: int|null, server_backup_revision_id: int|null}
     *
     * @throws \Omnichannel\Addons\Content\Services\ArticleEditor\ArticleEditorSessionException
     */
    public function resolveEditConflict(
        SeoArticle $article,
        string $choice,
        int $expectedDocumentVersion,
        array $local,
        ?int $userId = null,
    ): array {
        if (! in_array($choice, [self::CONFLICT_CHOICE_LOCAL, self::CONFLICT_CHOICE_SERVER], true)) {
            throw new \InvalidArgumentException('Unknown conflict choice.');
        }
        $localContent = trim((string) ($local['content'] ?? ''));
        if ($localContent === '') {
            throw new \InvalidArgumentException('Local draft content is empty.');
        }

        $articleId = (int) $article->getKey();
        $sessions = app(ArticleEditorSessionService::class);
        $versions = app(\Omnichannel\Addons\Content\Services\ArticleEditor\ArticleDocumentVersionService::class);

        $run = function () use ($articleId, $choice, $expectedDocumentVersion, $local, $localContent, $userId, $sessions, $versions): array {
            return \Illuminate\Support\Facades\DB::connection('omi_seo_ai')->transaction(function () use (
                $articleId,
                $choice,
                $expectedDocumentVersion,
                $local,
                $localContent,
                $userId,
                $sessions,
                $versions,
            ): array {
                $fresh = SeoArticle::query()->lockForUpdate()->findOrFail($articleId);
                $sessions->assertArticleEditable($fresh);
                // Another user's live editor session still owns the article → refuse.
                $sessions->assertNoActiveEditorSession($fresh, 'edit_conflict_resolve');
                // Final server revision check: what the user compared must still be current.
                $versions->assertExpected($fresh, $expectedDocumentVersion, [
                    'operation' => 'edit_conflict_resolve.'.$choice,
                    'article_id' => $articleId,
                ]);

                $server = $this->buildArticleCompareSnapshot($fresh);
                $localTitle = trim((string) ($local['title'] ?? ''));
                $localSlug = trim((string) ($local['slug'] ?? ''));
                $title = $localTitle !== '' ? $localTitle : $server['title'];
                // Fields the local draft does not carry keep the server value (no implicit merge of body).
                $localMeta = array_merge($server['seo_meta'], [
                    'seo_title' => $title,
                    'slug' => $localSlug !== '' ? $localSlug : (string) ($server['seo_meta']['slug'] ?? ''),
                    'conflict_backup' => self::CONFLICT_LOCAL_BACKUP,
                    'source' => 'local_draft',
                    'local_saved_at' => is_string($local['saved_at'] ?? null) ? $local['saved_at'] : null,
                    'base_document_version' => is_numeric($local['base_document_version'] ?? null)
                        ? (int) $local['base_document_version']
                        : null,
                    'conflict_server_document_version' => $expectedDocumentVersion,
                ]);

                $localRevision = $this->captureAfterSave($fresh, $title, $localContent, $localMeta, $userId, force: true);

                if ($choice === self::CONFLICT_CHOICE_SERVER) {
                    \App\Support\RuntimeLogger::info('seo.editor.conflict_resolved', [
                        'article_id' => $articleId,
                        'choice' => $choice,
                        'document_version' => $versions->current($fresh),
                        'local_revision_id' => $localRevision?->id,
                    ]);

                    return [
                        'choice' => $choice,
                        'document_version' => $versions->current($fresh),
                        'local_revision_id' => $localRevision !== null ? (int) $localRevision->id : null,
                        'server_backup_revision_id' => null,
                    ];
                }

                $serverBackup = null;
                if ($server['content'] !== '') {
                    $serverBackup = $this->captureAfterSave($fresh, $server['title'], $server['content'], array_merge($server['seo_meta'], [
                        'conflict_backup' => self::CONFLICT_SERVER_BACKUP,
                        'source' => 'server',
                        'document_version' => $expectedDocumentVersion,
                        'editor_document' => is_array($fresh->editor_document) ? $fresh->editor_document : null,
                        'editor_document_schema_version' => (int) ($fresh->editor_document_schema_version ?? 0) ?: null,
                        'editor_document_hash' => (string) ($fresh->editor_document_hash ?? '') ?: null,
                    ]), $userId, force: true);
                }

                if ($localRevision === null) {
                    throw new \RuntimeException('Could not store local draft revision.');
                }

                $restored = $this->restoreRevisionToArticle($fresh, $localRevision);

                // The local revision is now the applied version: no longer an "unapplied" backup.
                $appliedMeta = is_array($localRevision->seo_meta) ? $localRevision->seo_meta : [];
                unset($appliedMeta['conflict_backup']);
                $appliedMeta['conflict_resolution'] = 'local_applied';
                $appliedMeta['document_version'] = $versions->current($restored);
                $localRevision->update(['seo_meta' => $appliedMeta]);

                \App\Support\RuntimeLogger::info('seo.editor.conflict_resolved', [
                    'article_id' => $articleId,
                    'choice' => $choice,
                    'document_version' => $versions->current($restored),
                    'local_revision_id' => (int) $localRevision->id,
                    'server_backup_revision_id' => $serverBackup?->id,
                ]);

                return [
                    'choice' => $choice,
                    'document_version' => $versions->current($restored),
                    'local_revision_id' => (int) $localRevision->id,
                    'server_backup_revision_id' => $serverBackup !== null ? (int) $serverBackup->id : null,
                ];
            });
        };

        try {
            return \Omnichannel\Addons\Agent\Automation\Support\ActionSupport::withArticleLock($articleId, $run);
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() !== 'article_write_busy') {
                throw $exception;
            }

            throw \Omnichannel\Addons\Content\Services\ArticleEditor\ArticleEditorSessionException::make(
                'article_write_busy',
                'Article is currently being updated.',
                ['article_id' => $articleId],
                409,
            );
        }
    }

    /**
     * Current server version facts for the compare page — only verified data.
     *
     * @return array{document_version: int, updated_at: string|null, saved_by: string|null, source: string}
     */
    public function currentVersionMeta(SeoArticle $article): array
    {
        $version = max(1, (int) ($article->document_version ?? 1));
        $savedBy = null;
        $source = null;
        foreach ($this->listForArticle((int) $article->id) as $revision) {
            $meta = is_array($revision->seo_meta) ? $revision->seo_meta : [];
            if (($meta['conflict_backup'] ?? null) !== null) {
                continue;
            }
            if ((int) ($meta['document_version'] ?? 0) === $version) {
                $name = trim((string) ($revision->user?->name ?? ''));
                $savedBy = $name !== '' ? $name : ($revision->user_id === null ? 'Hệ thống' : null);
                $source = ($meta['conflict_resolution'] ?? null) === 'local_applied'
                    ? 'Bản local (xử lý xung đột)'
                    : (! empty($meta['ai_apply_baseline']) ? 'AI / hệ thống' : ($revision->user_id !== null ? 'Editor' : 'Hệ thống'));
            }
            break;
        }

        if ($source === null) {
            // No revision for this version (e.g. WP-linked article): fall back to write timestamps.
            $source = app(\Omnichannel\Addons\Content\Services\ArticleEditor\ArticleDocumentVersionService::class)
                ->systemContentNewerThanEditorSave($article) ? 'AI / hệ thống' : 'Editor';
        }

        return [
            'document_version' => $version,
            'updated_at' => $article->updated_at?->timezone(config('app.timezone'))->format('d/m/Y H:i:s'),
            'saved_by' => $savedBy,
            'source' => $source,
        ];
    }

    /**
     * @return array{title: string, content: string, seo_meta: array<string, mixed>}
     */
    public function buildArticleCompareSnapshot(SeoArticle $article): array
    {
        $article->loadMissing('articleMetas');

        $title = trim((string) ($article->title ?? ''));
        $content = trim((string) ($article->body ?? ''));
        if ($content === '') {
            $content = trim($this->wordPressContent->resolveEditorHtml($article));
        }

        return [
            'title' => $title,
            'content' => $content,
            'seo_meta' => $this->resolveSeoMetaSnapshot($article),
        ];
    }

    /**
     * @return array{title: string, content: string, seo_meta: array<string, mixed>, id: int, created_at: string|null}
     */
    public function buildRevisionComparePayload(SeoArticleRevision $revision): array
    {
        return [
            'id' => (int) $revision->id,
            'title' => (string) ($revision->title ?? ''),
            'content' => (string) ($revision->content ?? ''),
            'seo_meta' => is_array($revision->seo_meta) ? $revision->seo_meta : [],
            'created_at' => $revision->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $seoMeta
     */
    private function persistSeoMetaFromRevision(SeoArticle $article, array $seoMeta): void
    {
        $metaDescription = trim((string) ($seoMeta['meta_description'] ?? ''));
        $focusKeyword = trim((string) ($seoMeta['focus_keyword'] ?? ''));

        $article->articleMetas()->where('meta_key', 'seo_title')->delete();

        // A revision that never recorded a field says nothing about it: keep the current value.
        foreach (array_key_exists('meta_description', $seoMeta) ? ['seo_meta_description', 'meta_description'] : [] as $key) {
            if ($metaDescription === '') {
                $article->articleMetas()->where('meta_key', $key)->delete();

                continue;
            }

            $article->articleMetas()->updateOrCreate(
                ['meta_key' => $key],
                ['meta_value' => $metaDescription],
            );
        }

        $slug = trim((string) ($seoMeta['slug'] ?? ''));
        if ($slug !== '') {
            $article->update(['slug' => $slug]);
        }

        $siteId = (int) ($article->site_id ?? 0);
        $userId = (int) (auth()->id() ?? 0);
        if ($siteId > 0 && $userId > 0 && array_key_exists('focus_keyword', $seoMeta)) {
            \Omnichannel\Addons\SearchIntelligence\Support\KeywordFocusAttach::syncMainKeyword(
                $article,
                $siteId,
                $userId,
                $focusKeyword,
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveSeoMetaSnapshot(SeoArticle $article): array
    {
        $metas = $article->articleMetas;

        return [
            'seo_title' => trim((string) ($article->title ?? '')),
            'meta_description' => trim((string) (
                $metas->firstWhere('meta_key', 'seo_meta_description')?->meta_value
                ?? $metas->firstWhere('meta_key', 'meta_description')?->meta_value
                ?? ''
            )),
            'focus_keyword' => app(\Omnichannel\Addons\Seo\Services\SeoAnalyzerService::class)
                ->resolveFocusKeywordForArticle($article) ?? '',
            'seo_score' => $article->seoProfile?->seo_score !== null ? (float) $article->seoProfile->seo_score : null,
            'slug' => trim((string) ($article->slug ?? '')),
        ];
    }

    /**
     * Meta Description and focus keyword stored with the body a baseline keeps, so a restore brings them back
     * together. Only values that exist are recorded; an unreadable value never blocks the baseline.
     *
     * @return array{meta_description?: string, focus_keyword?: string}
     */
    private function storedSeoText(SeoArticle $article): array
    {
        try {
            $metas = $article->articleMetas()->whereIn('meta_key', ['seo_meta_description', 'meta_description', 'seo_focus_keyword'])->pluck('meta_value', 'meta_key');
        } catch (\Throwable) {
            return [];
        }

        return array_filter([
            'meta_description' => trim((string) ($metas['seo_meta_description'] ?? $metas['meta_description'] ?? '')),
            'focus_keyword' => trim((string) ($metas['seo_focus_keyword'] ?? '')),
        ], static fn (string $value): bool => $value !== '');
    }

    private function pruneOldRevisions(int $articleId): void
    {
        $keepIds = SeoArticleRevision::query()
            ->where('article_id', $articleId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAX_REVISIONS_PER_ARTICLE)
            ->pluck('id');

        if ($keepIds->isEmpty()) {
            return;
        }

        SeoArticleRevision::query()
            ->where('article_id', $articleId)
            ->whereNotIn('id', $keepIds->all())
            ->delete();
    }
}
