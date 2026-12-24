<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectGenerationKeyword;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectItemIdentity;
use Omnichannel\Addons\ContentProjects\Support\TaskTestContext;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordFocusAttach;
use Omnichannel\Addons\Seo\Services\SeoAnalyzerService;
use Omnichannel\Addons\WordPress\Services\ArticleWordPressSyncFlagService;

/**
 * For rewrite items: Content Project keyword is authority.
 * Persist CP keyword locally, protect it from inbound WordPress sync, then stamp prompt variables.
 * Outbound WordPress writes belong exclusively to explicit Publish/Update WordPress actions.
 */
final class ContentProjectRewriteKeywordCanonicalizer
{
    public const ERROR_MESSAGE = 'Không thể lưu từ khóa SEO nội bộ. Chưa bắt đầu rewrite.';

    public function __construct(
        private readonly SeoAnalyzerService $seoAnalyzer,
        private readonly ArticleWordPressSyncFlagService $syncFlags,
    ) {}

    /**
     * @throws \RuntimeException when CP keyword is explicit but WP/local sync fails
     */
    public function canonicalize(SeoProjectTask $task, TaskTestContext $context): TaskTestContext
    {
        $type = SeoProjectTask::normalizeType((string) ($task->type ?? $context->projectTaskType ?? ''));
        if ($type !== SeoProjectTask::TYPE_REWRITE) {
            return $context;
        }

        $article = $context->article;
        if (! $article instanceof SeoArticle) {
            return $context;
        }

        $article->loadMissing('articleMetas');
        $target = $this->selectTarget($task, $article);

        if (ContentProjectGenerationKeyword::effective($task) !== '') {
            $this->persistProjectKeywordLocally($article, $target);
            $article = $article->fresh('articleMetas') ?? $article;
            $verified = ContentProjectItemIdentity::normalize(
                $this->seoAnalyzer->resolveFocusKeywordForArticle($article),
            );
            if (mb_strtolower($verified) !== mb_strtolower($target)) {
                throw new \RuntimeException(self::ERROR_MESSAGE);
            }
        }

        $variables = $context->variables;
        if ($target !== '') {
            $variables['focus_keyword'] = $target;
            $variables['keyword'] = $target;
        }

        return $context
            ->withArticle($article, $context->isNewArticle, $context->matchedBy)
            ->withVariables($variables);
    }

    /**
     * Rewrite keyword target without side effects (shared by the Generator and the External Agent):
     * keyword set on the item (override, then keyword) → article focus keyword → legacy source_content → article title.
     * source_content of a rewrite is usually the old title: it must not replace the keyword the article already targets.
     */
    public function selectTarget(SeoProjectTask $task, SeoArticle $article): string
    {
        $explicit = ContentProjectGenerationKeyword::hasOverride($task)
            || ContentProjectGenerationKeyword::normalize((string) ($task->keyword ?? '')) !== '';
        if (! $explicit) {
            $article->loadMissing('articleMetas');
            $currentKeyword = ContentProjectItemIdentity::normalize(
                $this->seoAnalyzer->resolveFocusKeywordForArticle($article),
            );
            if ($currentKeyword !== '') {
                return $currentKeyword;
            }
        }

        $projectKeyword = ContentProjectGenerationKeyword::effective($task);
        if ($projectKeyword !== '') {
            return Keyword::preparePhraseForStorage($projectKeyword);
        }

        return ContentProjectItemIdentity::normalize(
            $article->title !== null ? (string) $article->title : null,
        );
    }

    private function persistProjectKeywordLocally(SeoArticle $article, string $keyword): void
    {
        $siteId = (int) ($article->site_id ?? 0);
        $articleId = (int) $article->getKey();
        if ($siteId <= 0 || $articleId <= 0) {
            throw new \RuntimeException(self::ERROR_MESSAGE);
        }

        $userId = auth()->id() !== null ? (int) auth()->id() : 0;
        if ($userId <= 0) {
            $userId = (int) ($article->user_id ?? 0);
        }
        if ($userId <= 0) {
            $userId = 1;
        }

        $article->getConnection()->transaction(function () use ($article, $siteId, $userId, $keyword): void {
            KeywordFocusAttach::syncMainKeyword(
                $article,
                $siteId,
                $userId,
                $keyword,
            );
            $this->syncFlags->markLocalEditPending($article);
        });

        // Keep the pending flag even when Writing later fails: inbound WordPress sync must not
        // restore a stale provider keyword over the Content Project planning keyword.
        $article->unsetRelation('articleMetas');
        $article->load('articleMetas');
    }
}
