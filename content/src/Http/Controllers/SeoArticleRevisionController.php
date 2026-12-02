<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Http\Controllers;

use Omnichannel\Addons\Content\Filament\Resources\ArticleResource;
use Omnichannel\Addons\Content\Http\Requests\SeoArticleRevisionRestoreRequest;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoArticleRevision;
use Omnichannel\Addons\Content\Services\SeoArticleRevisionService;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class SeoArticleRevisionController extends Controller
{
    public function __construct(
        private readonly SeoArticleRevisionService $revisionService,
    ) {}

    public function compare(Request $request, SeoArticle $article): View
    {
        abort_unless($this->canAccessArticle($article), 403);

        $article->loadMissing('articleMetas');
        $revisions = $this->revisionService->listForArticle((int) $article->id);

        return view('seo-content-ai::articles.revisions-compare', [
            'article' => $article,
            'editUrl' => ArticleResource::panelUrl('edit', ['record' => $article]),
            'restoreUrl' => route('seo.articles.revisions.restore', ['article' => $article]),
            'revisionDetailUrlTemplate' => route('seo.articles.revisions.show', [
                'article' => $article,
                'revision' => '__REVISION__',
            ]),
            'revisions' => $revisions->map(
                fn (SeoArticleRevision $revision): array => $this->revisionOption($revision),
            )->values()->all(),
            'current' => $this->revisionService->buildArticleCompareSnapshot($article),
            // Edit conflict mode: local draft (browser storage) is prepended client-side.
            'conflictMode' => $request->boolean('conflict') && ArticleResource::canEdit($article),
            'currentMeta' => $this->revisionService->currentVersionMeta($article),
            'resolveConflictUrl' => route('seo.articles.revisions.resolve-conflict', ['article' => $article]),
            'currentUserId' => (int) (auth()->id() ?? 0),
        ]);
    }

    /**
     * Edit conflict: "Sử dụng bản local" / "Giữ bản server". JSON so the page keeps the local
     * draft on any failure (409 server changed, 423 locked, 5xx) and only clears it on success.
     */
    public function resolveConflict(Request $request, SeoArticle $article): JsonResponse
    {
        abort_unless(ArticleResource::canEdit($article), 403);

        $data = $request->validate([
            'choice' => ['required', 'string', 'in:'.SeoArticleRevisionService::CONFLICT_CHOICE_LOCAL.','.SeoArticleRevisionService::CONFLICT_CHOICE_SERVER],
            'expected_document_version' => ['required', 'integer', 'min:1'],
            'local' => ['required', 'array'],
            'local.content' => ['required', 'string', 'min:1'],
            'local.title' => ['nullable', 'string', 'max:500'],
            'local.slug' => ['nullable', 'string', 'max:500'],
            'local.saved_at' => ['nullable', 'string', 'max:64'],
            'local.base_document_version' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $result = $this->revisionService->resolveEditConflict(
                $article,
                (string) $data['choice'],
                (int) $data['expected_document_version'],
                (array) $data['local'],
                auth()->id() !== null ? (int) auth()->id() : null,
            );
        } catch (\Omnichannel\Addons\Content\Services\ArticleEditor\ArticleEditorSessionException $exception) {
            return response()->json([
                'success' => false,
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
                'actual_document_version' => $exception->context['actual_document_version'] ?? null,
            ], $exception->httpStatus);
        } catch (\InvalidArgumentException $exception) {
            return response()->json([
                'success' => false,
                'code' => 'invalid_conflict_payload',
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            ...$result,
            'edit_url' => ArticleResource::panelUrl('edit', ['record' => $article->fresh() ?? $article]),
        ]);
    }

    public function restore(
        SeoArticleRevisionRestoreRequest $request,
        SeoArticle $article,
    ): RedirectResponse {
        abort_unless(ArticleResource::canEdit($article), 403);

        try {
            app(\Omnichannel\Addons\Content\Services\ArticleEditor\ArticleEditorSessionService::class)
                ->assertNoActiveEditorSession($article, 'revision_restore');
        } catch (\Omnichannel\Addons\Content\Services\ArticleEditor\ArticleEditorSessionException $exception) {
            return redirect()
                ->back()
                ->with('seo_revision_restore_blocked', $exception->getMessage());
        }

        $revisionId = (int) $request->validated('revision_id');
        $revision = $this->revisionService->findForArticle((int) $article->id, $revisionId);
        abort_if($revision === null, 404);

        $this->revisionService->restoreRevisionToArticle($article, $revision);

        return redirect()
            ->to(ArticleResource::panelUrl('edit', ['record' => $article->fresh()]))
            ->with('seo_revision_restored', 'Đã khôi phục nội dung từ phiên bản lịch sử. Hãy kiểm tra và lưu lại nếu cần.');
    }

    /**
     * JSON detail endpoint for compare page (also used by legacy API path).
     */
    public function show(SeoArticle $article, int $revision): JsonResponse
    {
        abort_unless($this->canAccessArticle($article), 403);

        $record = $this->revisionService->findForArticle((int) $article->id, $revision);
        abort_if($record === null, 404);

        return response()->json([
            'success' => true,
            'revision' => $this->revisionService->buildRevisionComparePayload($record),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function revisionOption(SeoArticleRevision $revision): array
    {
        $createdAt = $revision->created_at;
        $meta = is_array($revision->seo_meta) ? $revision->seo_meta : [];
        $backup = (string) ($meta['conflict_backup'] ?? '');
        $tag = match ($backup) {
            SeoArticleRevisionService::CONFLICT_LOCAL_BACKUP => ' [Backup bản local – chưa áp dụng]',
            SeoArticleRevisionService::CONFLICT_SERVER_BACKUP => ' [Backup bản server – trước khi dùng bản local]',
            default => ($meta['conflict_resolution'] ?? null) === 'local_applied' ? ' [Bản local đã áp dụng]' : '',
        };

        return [
            'id' => (int) $revision->id,
            'kind' => $backup !== '' ? 'conflict_backup' : 'revision',
            'label' => ($createdAt !== null
                ? $createdAt->timezone(config('app.timezone'))->format('d/m/Y H:i')
                : '—').' - bởi '.(
                    trim((string) ($revision->user?->name ?? '')) !== ''
                        ? trim((string) $revision->user->name)
                        : 'Hệ thống'
                ).$tag,
        ];
    }

    private function canAccessArticle(SeoArticle $article): bool
    {
        return SeoAccessControl::canAccessArticle($article);
    }
}
