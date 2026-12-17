<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Services\SyncExclusion;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\WordPress\Services\ArticleWordPressSyncFlagService;

/**
 * Decides whether an imported copy of an excluded WP post may be soft-deleted.
 *
 * Fail-closed: any sign of local work or workflow data preserves the article (it is never
 * soft-deleted automatically) and the reasons are reported back to WP Bridge Settings.
 * Read-only probes; a probe error counts as "preserve".
 */
final class WordPressSyncExclusionRetentionPolicy
{
    public const REASON_LOCAL_EDITS = 'local_edits';

    public const REASON_AI_CONTENT = 'ai_content';

    public const REASON_EDITOR_REVISIONS = 'editor_revisions';

    public const REASON_AI_HISTORY = 'ai_history_applied';

    public const REASON_PROJECT_TASK = 'content_project_task';

    public const REASON_SCHEDULED = 'scheduled_publish';

    public const REASON_PROBE_FAILED = 'probe_failed';

    /** @var array<string, bool> */
    private array $tables = [];

    public function __construct(
        private readonly ArticleWordPressSyncFlagService $syncFlags,
    ) {}

    /**
     * @return list<string> empty = safe to soft-delete
     */
    public function preserveReasons(SeoArticle $article): array
    {
        $reasons = [];
        $articleId = (int) $article->getKey();

        try {
            if ($this->syncFlags->hasUnpublishedChanges($article) || $this->syncFlags->hasDataOutOfSync($article)) {
                $reasons[] = self::REASON_LOCAL_EDITS;
            }
            if (($article->getAttributes()['last_ai_content_at'] ?? null) !== null) {
                $reasons[] = self::REASON_AI_CONTENT;
            }
            if (strtolower(trim((string) ($article->getAttributes()['status'] ?? ''))) === 'scheduled') {
                $reasons[] = self::REASON_SCHEDULED;
            }
            if ($this->rowsExist('seo_article_revisions', $articleId)) {
                $reasons[] = self::REASON_EDITOR_REVISIONS;
            }
            if ($this->rowsExist('seo_article_ai_history_applies', $articleId)) {
                $reasons[] = self::REASON_AI_HISTORY;
            }
            if ($this->rowsExist('seo_project_tasks', $articleId, softDeletes: true)) {
                $reasons[] = self::REASON_PROJECT_TASK;
            }
        } catch (\Throwable) {
            $reasons[] = self::REASON_PROBE_FAILED;
        }

        return array_values(array_unique($reasons));
    }

    public static function label(string $reason): string
    {
        return match ($reason) {
            self::REASON_LOCAL_EDITS => 'Có nội dung chỉnh sửa trên SEO-OPS chưa đồng bộ',
            self::REASON_AI_CONTENT => 'Có nội dung AI đã tạo',
            self::REASON_EDITOR_REVISIONS => 'Có lịch sử phiên bản trong Editor',
            self::REASON_AI_HISTORY => 'Có kết quả AI đã áp dụng',
            self::REASON_PROJECT_TASK => 'Đang thuộc Content Project',
            self::REASON_SCHEDULED => 'Đang lên lịch xuất bản',
            self::REASON_PROBE_FAILED => 'Không kiểm tra được dữ liệu — giữ lại để an toàn',
            default => $reason,
        };
    }

    private function rowsExist(string $table, int $articleId, bool $softDeletes = false): bool
    {
        if ($articleId <= 0 || ! $this->hasTable($table)) {
            return false;
        }

        $query = DB::connection('omi_seo_ai')->table($table)->where('article_id', $articleId);
        if ($softDeletes && $this->hasColumn($table, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->exists();
    }

    private function hasTable(string $table): bool
    {
        return $this->tables[$table] ??= Schema::connection('omi_seo_ai')->hasTable($table);
    }

    private function hasColumn(string $table, string $column): bool
    {
        return $this->tables[$table.'.'.$column] ??= Schema::connection('omi_seo_ai')->hasColumn($table, $column);
    }
}
