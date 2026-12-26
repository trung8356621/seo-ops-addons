<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleEditor\ArticleEditorSessionException;
use Omnichannel\Addons\Content\Services\ArticleEditor\ArticleEditorSessionService;
use Omnichannel\Addons\Content\Services\ArticleEditorPersistService;
use Omnichannel\Addons\Content\Services\SeoArticleRevisionService;
use Omnichannel\Addons\Content\Support\ArticleEditorSaveContext;
use Omnichannel\Addons\Content\Support\ArticleWordPressPostType;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;

/**
 * V0.6 WP8 — Quick Fix of ONE anchor text / internal link without a rewrite or a Content Project.
 *
 * Exactly one <a> element is changed (located by link map target + anchor text; an ambiguous match needs the
 * occurrence index from the preview). No global replace. Guards: website, document_version + body hash from the
 * preview, no active editor session, no open Content Project task on the article, no scheduled publish. The body
 * is written through the editor persist pipeline (baseline revision, post-save side effects that rebuild link
 * maps), and the change is tracked as a seo_quick_fix_items row (operation link_anchor / link_url) whose sync state
 * only becomes `synced` when the existing WordPress sync confirms it. Sync is a separate explicit Manager action.
 */
final class QuickFixLinkService
{
    private const C = 'omi_seo_ai';

    private const OPEN_TASK_EXCLUDED = ['completed', 'cancelled', 'archived', 'published', 'done'];

    public function __construct(
        private readonly ArticleEditorPersistService $persist,
        private readonly SeoArticleRevisionService $revisions,
    ) {}

    /** @return array<string, mixed> */
    public function preview(int $siteId, int $linkId, ?string $runRef = null): array
    {
        if ($runRef !== null && ! $this->linkExists($siteId, $linkId)) {
            // The save pipeline rebuilds the article's link map after an apply, so the original link id is gone:
            // follow the Quick Fix to the rebuilt link element it produced (same article, new anchor/url).
            $item = $this->item($siteId, $runRef);
            $maps = $item ? (json_decode((string) $item->result, true)['link_maps'] ?? []) : [];
            $next = isset($maps[0]['id']) ? (int) $maps[0]['id'] : 0;
            if ($next > 0 && $next !== $linkId && $this->linkExists($siteId, $next)) {
                return $this->preview($siteId, $next, $runRef);
            }
            if ($item !== null) {
                return ['link' => null, 'article' => null, 'occurrences' => [], 'scope' => 'one_link_element', 'blockers' => [], 'tracking' => $this->tracking($siteId, $runRef)];
            }
        }
        $link = $this->link($siteId, $linkId);
        $article = SeoArticle::query()->whereKey((int) $link->source_article_id)->where('site_id', $siteId)->whereNull('deleted_at')->first();
        if (! $article instanceof SeoArticle) {
            throw new \RuntimeException('LINK_SOURCE_NOT_IN_WEBSITE: source article not found in this website.', 404);
        }
        $body = (string) $article->body;
        $targetUrl = $this->targetUrl($link);
        $occ = $this->occurrences($body, (string) $link->anchor_text, $targetUrl);

        return [
            'link' => ['link_id' => (int) $link->id, 'anchor' => (string) $link->anchor_text, 'keyword_ref' => $link->keyword_id ? 'keyword:'.(int) $link->keyword_id : null,
                'keyword' => $link->keyword_id ? DB::connection(self::C)->table('keywords')->where('id', $link->keyword_id)->value('phrase') : null,
                'target_ref' => $link->target_article_id ? 'article:'.(int) $link->target_article_id : null, 'target_url' => $targetUrl, 'link_type' => (string) $link->link_type],
            'article' => ['ref' => 'article:'.(int) $article->id, 'title' => (string) $article->title, 'status' => (string) $article->status,
                'url' => DB::connection(self::C)->table('article_meta')->where('article_id', $article->id)->where('meta_key', 'wp_permalink')->value('meta_value'),
                'document_version' => (int) ($article->document_version ?? 1), 'body_hash' => hash('sha256', $body)],
            'occurrences' => array_map(static fn ($o) => ['index' => $o['index'], 'href' => $o['href'], 'text' => $o['text'], 'context' => $o['context']], $occ),
            'scope' => 'one_link_element',
            'blockers' => $this->blockers($article),
            'tracking' => $runRef !== null ? $this->tracking($siteId, $runRef) : $this->latestTracking($siteId, (int) $article->id, (int) $link->id),
        ];
    }

    /**
     * @param  array<string, mixed>  $input  {link_id, occurrence?, new_anchor?, new_url?, expected_version, expected_body_hash}
     * @return array{status: int, body: array<string, mixed>}
     */
    public function apply(int $siteId, array $input, int $actorId): array
    {
        $link = $this->link($siteId, (int) ($input['link_id'] ?? 0));
        $newAnchor = isset($input['new_anchor']) ? trim((string) $input['new_anchor']) : '';
        $newUrl = isset($input['new_url']) ? trim((string) $input['new_url']) : '';
        if ($newAnchor === '' && $newUrl === '') {
            return $this->error(422, 'nothing_to_change', 'Nhập anchor mới hoặc URL đích mới.');
        }
        if ($newUrl !== '' && preg_match('#^https?://[^\s"<>]+$#i', $newUrl) !== 1) {
            return $this->error(422, 'invalid_url', 'URL đích phải là http(s) hợp lệ.');
        }
        if (mb_strlen($newAnchor) > 200) {
            return $this->error(422, 'anchor_too_long', 'Anchor tối đa 200 ký tự.');
        }
        $article = SeoArticle::query()->whereKey((int) $link->source_article_id)->where('site_id', $siteId)->whereNull('deleted_at')->first();
        if (! $article instanceof SeoArticle) {
            return $this->error(404, 'link_source_not_in_website', 'Bài chứa liên kết không thuộc website.');
        }
        if (($b = $this->blockers($article)) !== []) {
            return $this->error(409, 'article_busy', 'Không sửa được lúc này: '.implode(', ', $b).'.');
        }
        $body = (string) $article->body;
        if ((int) ($input['expected_version'] ?? -1) !== (int) ($article->document_version ?? 1) || ! hash_equals((string) ($input['expected_body_hash'] ?? ''), hash('sha256', $body))) {
            return $this->error(409, 'concurrent_article_change', 'Bài đã thay đổi sau khi xem trước. Mở lại xem trước để kiểm tra.');
        }
        $occ = $this->occurrences($body, (string) $link->anchor_text, $this->targetUrl($link));
        if ($occ === []) {
            return $this->error(409, 'link_not_found', 'Không tìm thấy đúng liên kết trong nội dung hiện tại.');
        }
        $index = isset($input['occurrence']) ? (int) $input['occurrence'] : null;
        if ($index === null && count($occ) > 1) {
            return $this->error(409, 'ambiguous_link', 'Có '.count($occ).' liên kết giống nhau: chọn đúng vị trí cần sửa.');
        }
        $target = null;
        foreach ($occ as $o) {
            if ($index === null || $o['index'] === $index) {
                $target = $o;
                break;
            }
        }
        if ($target === null) {
            return $this->error(409, 'occurrence_not_found', 'Vị trí liên kết đã chọn không còn.');
        }
        $open = $target['open'];
        if ($newUrl !== '') {
            $open = preg_replace('/\bhref\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', 'href="'.htmlspecialchars($newUrl, ENT_QUOTES).'"', $open, 1) ?? $open;
        }
        $inner = $newAnchor !== '' ? htmlspecialchars($newAnchor, ENT_QUOTES | ENT_HTML5, 'UTF-8', false) : $target['inner'];
        $html = substr($body, 0, $target['start']).$open.$inner.'</a>'.substr($body, $target['end']);
        // Structural guard: exactly the selected element changed (same length outside it).
        $tail = strlen($body) - $target['end'];
        if (substr($html, 0, $target['start']) !== substr($body, 0, $target['start']) || substr($html, strlen($html) - $tail) !== substr($body, $target['end'])) {
            return $this->error(409, 'structure_changed', 'Thay đổi vượt ra ngoài liên kết đã chọn.');
        }

        $ref = 'qfl_'.Str::lower((string) Str::ulid());
        $db = DB::connection(self::C);
        $activeKey = "{$siteId}:{$article->id}:link:{$link->id}";
        if ($db->table('seo_quick_fix_items')->where('active_key', $activeKey)->exists()) {
            return $this->error(409, 'link_fix_in_progress', 'Liên kết này đang có một Quick Fix chưa đồng bộ xong.');
        }
        $written = $this->persistBody($article, $body, $html);
        if ($written['status'] !== 'written') {
            return $this->error(409, (string) ($written['reason'] ?? 'not_written'), 'Không ghi được nội dung (bài vừa thay đổi hoặc đang được sửa).');
        }
        $fresh = SeoArticle::query()->findOrFail((int) $article->id);
        app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->record($fresh, \Omnichannel\Addons\Content\Models\SeoArticleRelease::STAFF_EDIT, $actorId, ['channel' => 'quick_fix_link', 'run_ref' => $ref]);
        $runId = $db->table('seo_quick_fix_runs')->insertGetId(['run_ref' => $ref, 'site_id' => $siteId, 'plan_ref' => isset($input['plan_ref']) ? mb_substr((string) $input['plan_ref'], 0, 80) : null,
            'group_key' => 'quick_fix.link', 'status' => 'completed', 'operations' => json_encode(['link']), 'total' => 1, 'created_by' => $actorId,
            'started_at' => now(), 'finished_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $db->table('seo_quick_fix_items')->insert(['run_id' => $runId, 'site_id' => $siteId, 'article_id' => (int) $article->id,
            'operation' => $newUrl !== '' ? 'link_url' : 'link_anchor', 'state' => 'applied_pending_sync',
            'input' => json_encode(['link_id' => (int) $link->id, 'old_anchor' => (string) $link->anchor_text, 'new_anchor' => $newAnchor ?: null, 'old_url' => $target['href'], 'new_url' => $newUrl ?: null, 'occurrence' => $target['index']], JSON_UNESCAPED_UNICODE),
            'result' => json_encode(['document_version' => (int) ($fresh->document_version ?? 1), 'body_hash' => hash('sha256', (string) $fresh->body), 'link_maps' => $this->linkMapsAfter((int) $article->id, $newAnchor ?: (string) $link->anchor_text)], JSON_UNESCAPED_UNICODE),
            'attempts' => 0, 'active_key' => $activeKey, 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return ['status' => 200, 'body' => ['run_ref' => $ref, 'state' => 'applied_pending_sync', 'tracking' => $this->tracking($siteId, $ref),
            'note' => 'Đã sửa đúng một liên kết trong SEO-OPS (có revision). Chưa đồng bộ WordPress: bấm "Sync WordPress" khi được phép.']];
    }

    /**
     * Explicit Manager sync of the fixed article through the existing manual WordPress sync. Only a confirmed
     * success marks the item synced (and frees it); a queued sync stays `sync_queued` until the queue reports
     * completion; failures keep the item retryable. Never enables WordPress delivery globally.
     *
     * @param  array<string, mixed>  $input  {run_ref}
     * @return array{status: int, body: array<string, mixed>}
     */
    public function sync(int $siteId, array $input, int $actorId): array
    {
        $runRef = (string) ($input['run_ref'] ?? '');
        $item = $this->item($siteId, $runRef);
        if ($item === null) {
            return $this->error(404, 'quick_fix_not_found', 'Quick Fix không tồn tại trong website.');
        }
        if ($item->state === 'synced') {
            return ['status' => 200, 'body' => ['run_ref' => $runRef, 'state' => 'synced', 'tracking' => $this->tracking($siteId, $runRef)]];
        }
        $article = SeoArticle::query()->findOrFail((int) $item->article_id);
        $db = DB::connection(self::C);
        $state = 'sync_failed';
        $detail = [];
        try {
            $user = User::query()->findOrFail($actorId);
            auth()->setUser($user);
            $svc = app(\Omnichannel\Addons\WordPress\Services\WordPressManualSyncService::class);
            $r = $svc->resyncQueued($article, $user, 'native_manager.quick_fix_link');
            $status = (string) ($r['status'] ?? '');
            $detail = ['dispatch_status' => $status, 'success' => (bool) ($r['success'] ?? false), 'message' => mb_substr((string) ($r['message'] ?? ''), 0, 500)];
            $state = ! ($r['success'] ?? false) ? 'sync_failed' : (in_array($status, ['post_publish_synced', 'rewrite_existing_synced', 'synced'], true) ? 'synced' : 'sync_queued');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $detail = ['error' => 'sync_forbidden', 'http' => $e->getStatusCode()];
        } catch (\Throwable $e) {
            report($e);
            $detail = ['error' => mb_substr($e->getMessage(), 0, 300)];
        }
        $prev = json_decode((string) $item->result, true) ?: [];
        $db->table('seo_quick_fix_items')->where('id', $item->id)->update([
            'state' => $state, 'attempts' => (int) $item->attempts + 1, 'result' => json_encode(array_merge($prev, ['sync' => $detail, 'sync_at' => now()->toIso8601String()]), JSON_UNESCAPED_UNICODE),
            'error_code' => $state === 'sync_failed' ? (string) ($detail['error'] ?? $detail['dispatch_status'] ?? 'sync_failed') : null,
            'error_message' => $state === 'sync_failed' ? mb_substr((string) ($detail['message'] ?? ''), 0, 1000) : null,
            'active_key' => $state === 'synced' ? null : $item->active_key, 'finished_at' => $state === 'synced' ? now() : null, 'updated_at' => now(),
        ]);

        return ['status' => 200, 'body' => ['run_ref' => $runRef, 'state' => $state, 'detail' => $detail, 'tracking' => $this->tracking($siteId, $runRef)]];
    }

    /** @return array<string, mixed>|null current state; a queued sync is promoted from the WordPress queue meta */
    public function tracking(int $siteId, string $runRef): ?array
    {
        $item = $this->item($siteId, $runRef);
        if ($item === null) {
            return null;
        }
        if ($item->state === 'sync_queued') {
            try {
                $article = SeoArticle::query()->find((int) $item->article_id);
                $meta = $article ? app(\Omnichannel\Addons\WordPress\Services\ArticleWpSyncQueueService::class)->readQueueMeta($article) : [];
                $q = (string) ($meta['status'] ?? '');
                if (in_array($q, ['completed', 'synced'], true)) {
                    DB::connection(self::C)->table('seo_quick_fix_items')->where('id', $item->id)->update(['state' => 'synced', 'active_key' => null, 'finished_at' => now(), 'updated_at' => now()]);
                    $item->state = 'synced';
                } elseif (in_array($q, ['failed', 'stale', 'cancelled'], true)) {
                    DB::connection(self::C)->table('seo_quick_fix_items')->where('id', $item->id)->update(['state' => 'sync_failed', 'error_code' => 'wp_queue_'.$q, 'updated_at' => now()]);
                    $item->state = 'sync_failed';
                }
            } catch (\Throwable) {
                // queue unreadable: keep sync_queued
            }
        }

        return ['run_ref' => $runRef, 'state' => (string) $item->state, 'operation' => (string) $item->operation, 'article_ref' => 'article:'.(int) $item->article_id,
            'input' => json_decode((string) $item->input, true), 'result' => json_decode((string) $item->result, true), 'attempts' => (int) $item->attempts,
            'error_code' => $item->error_code, 'retryable' => in_array($item->state, ['sync_failed', 'applied_pending_sync'], true), 'complete' => $item->state === 'synced'];
    }

    private function latestTracking(int $siteId, int $articleId, int $linkId): ?array
    {
        $row = DB::connection(self::C)->table('seo_quick_fix_items as i')->join('seo_quick_fix_runs as r', 'r.id', '=', 'i.run_id')
            ->where('i.site_id', $siteId)->where('i.article_id', $articleId)->whereIn('i.operation', ['link_anchor', 'link_url'])
            ->where('i.input', 'like', '%"link_id":'.$linkId.',%')->orderByDesc('i.id')->value('r.run_ref');

        return $row ? $this->tracking($siteId, (string) $row) : null;
    }

    private function item(int $siteId, string $runRef): ?object
    {
        return DB::connection(self::C)->table('seo_quick_fix_items as i')->join('seo_quick_fix_runs as r', 'r.id', '=', 'i.run_id')
            ->where('r.run_ref', $runRef)->where('r.site_id', $siteId)->whereIn('i.operation', ['link_anchor', 'link_url'])
            ->first(['i.id', 'i.article_id', 'i.operation', 'i.state', 'i.input', 'i.result', 'i.attempts', 'i.error_code', 'i.active_key']);
    }

    private function linkExists(int $siteId, int $linkId): bool
    {
        return DB::connection(self::C)->table('seo_link_maps as l')->join('articles as a', 'a.id', '=', 'l.source_article_id')
            ->where('l.id', $linkId)->where('a.site_id', $siteId)->exists();
    }

    private function link(int $siteId, int $linkId): object
    {
        $link = DB::connection(self::C)->table('seo_link_maps as l')->join('articles as a', 'a.id', '=', 'l.source_article_id')
            ->where('l.id', $linkId)->where('a.site_id', $siteId)->first(['l.*']);
        if (! $link) {
            throw new \RuntimeException('LINK_NOT_FOUND: link not found in this website.', 404);
        }

        return $link;
    }

    private function targetUrl(object $link): ?string
    {
        if ($link->target_article_id) {
            $u = DB::connection(self::C)->table('article_meta')->where('article_id', $link->target_article_id)->where('meta_key', 'wp_permalink')->value('meta_value');
            if (is_string($u) && $u !== '') {
                return $u;
            }
        }

        return isset($link->target_external_url) && $link->target_external_url ? (string) $link->target_external_url : null;
    }

    /**
     * <a> elements whose text equals the anchor (case/space-insensitive) and whose href points to the target
     * (path compare; any href when the target URL is unknown). Byte offsets into the body.
     *
     * @return list<array{index: int, start: int, end: int, open: string, inner: string, href: ?string, text: string, context: string}>
     */
    private function occurrences(string $body, string $anchor, ?string $targetUrl): array
    {
        $norm = static fn (string $s): string => mb_strtolower(trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? ''));
        $want = $norm($anchor);
        $path = static function (?string $u): ?string {
            if ($u === null || $u === '') {
                return null;
            }
            $p = parse_url(html_entity_decode($u, ENT_QUOTES));

            return rtrim(mb_strtolower((string) ($p['path'] ?? '')), '/').(isset($p['query']) ? '?'.$p['query'] : '');
        };
        $targetPath = $path($targetUrl);
        $out = [];
        if ($want === '' || preg_match_all('#(<a\b[^>]*>)(.*?)</a>#is', $body, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === false) {
            return [];
        }
        $i = 0;
        foreach ($m as $hit) {
            $open = $hit[1][0];
            $inner = $hit[2][0];
            $start = (int) $hit[0][1];
            $href = preg_match('/\bhref\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $open, $h) === 1 ? ($h[2] ?? '') . ($h[3] ?? '') . ($h[4] ?? '') : null;
            if ($norm($inner) !== $want) {
                continue;
            }
            if ($targetPath !== null && $path($href) !== $targetPath) {
                continue;
            }
            $out[] = ['index' => $i++, 'start' => $start, 'end' => $start + strlen($hit[0][0]), 'open' => $open, 'inner' => $inner, 'href' => $href, 'text' => $norm($inner),
                'context' => mb_substr(trim(strip_tags(substr($body, max(0, $start - 160), 160).'【'.$inner.'】'.substr($body, $start + strlen($hit[0][0]), 160))), 0, 400)];
        }

        return $out;
    }

    /** @return list<string> */
    private function blockers(SeoArticle $article): array
    {
        $out = [];
        try {
            app(ArticleEditorSessionService::class)->assertNoActiveEditorSession($article, 'quick_fix_link');
        } catch (ArticleEditorSessionException) {
            $out[] = 'đang có người mở bài trong trình soạn thảo';
        }
        $tasks = SeoProjectTask::query()->where('article_id', (int) $article->id)->whereNull('archived_at')->whereNotIn('status', self::OPEN_TASK_EXCLUDED)->count();
        if ($tasks > 0) {
            $out[] = "bài đang có {$tasks} công việc Content Project chưa hoàn tất";
        }
        if (SeoProjectTask::query()->where('article_id', (int) $article->id)->whereNotNull('scheduled_publish_at')->whereNull('archived_at')->exists()) {
            $out[] = 'bài đang có lịch publish';
        }

        return $out;
    }

    /** @return array{status: string, reason?: string} same guarded write as the Language Repair system writer */
    private function persistBody(SeoArticle $article, string $expectedBody, string $html): array
    {
        $articleId = (int) $article->getKey();
        $expectedVersion = (int) ($article->document_version ?? 1);
        $context = null;
        $outcome = DB::connection(self::C)->transaction(function () use ($articleId, $expectedBody, $expectedVersion, $html, &$context): array {
            $row = SeoArticle::query()->whereKey($articleId)->lockForUpdate()->first();
            if (! $row instanceof SeoArticle) {
                return ['status' => 'deferred', 'reason' => 'article_missing'];
            }
            if (! hash_equals(hash('sha256', $expectedBody), hash('sha256', (string) $row->body)) || (int) ($row->document_version ?? 1) !== $expectedVersion) {
                return ['status' => 'deferred', 'reason' => 'concurrent_article_change'];
            }
            app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->ensureCurrent($row, 'quick_fix_link');
            $owner = $row->user_id;
            $title = trim((string) ($row->title ?? ''));
            $this->revisions->ensureBaselineBeforeAiApply($row, $expectedBody, $title, ['quick_fix_link_baseline' => true], null);
            $context = ArticleEditorSaveContext::fromBundle($row, [
                'article_meta' => ['title' => $title, 'slug' => (string) ($row->slug ?? '')],
                'publish_box' => ['post_type' => ArticleWordPressPostType::resolve($row), 'status' => (string) ($row->status ?? 'draft')],
            ]);
            $this->persist->writeArticleRow($row, $context, $html);
            if ((string) (SeoArticle::query()->whereKey($articleId)->value('user_id') ?? '') !== (string) ($owner ?? '')) {
                SeoArticle::query()->whereKey($articleId)->toBase()->update(['user_id' => $owner]);
            }

            return ['status' => 'written'];
        });
        if ($outcome['status'] !== 'written') {
            return $outcome;
        }
        $fresh = SeoArticle::query()->findOrFail($articleId);
        try {
            // revision capture + link map / keyword relation rebuild of the existing save pipeline
            $this->persist->runAfterPersistSideEffects($fresh, $context, (string) $fresh->body);
        } catch (\Throwable $e) {
            Log::warning('quick_fix_link.after_persist_side_effects_failed', ['article_id' => $articleId, 'error' => $e->getMessage()]);
        }

        return ['status' => 'written'];
    }

    /** @return list<array<string, mixed>> link maps of the article carrying the new anchor (relationship refresh check) */
    private function linkMapsAfter(int $articleId, string $anchor): array
    {
        return DB::connection(self::C)->table('seo_link_maps')->where('source_article_id', $articleId)
            ->whereRaw('LOWER(anchor_text) = ?', [mb_strtolower($anchor)])->limit(10)
            ->get(['id', 'keyword_id', 'target_article_id', 'anchor_text'])->map(static fn ($r) => (array) $r)->all();
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function error(int $status, string $code, string $message): array
    {
        return ['status' => $status, 'body' => ['error' => ['code' => $code, 'message' => $message]]];
    }
}
