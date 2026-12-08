<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Business\Handlers;

use Omnichannel\Addons\AgentRuntime\Business\BusinessAnswer;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRequest;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponse;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Support\ArticleContentClassification;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordTopicAssignmentStats;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordUiInventoryQuery;

/**
 * OS10 — site inventory totals across domains, from database aggregates only (no rows, no model call).
 * Articles follow the website-inventory definition (D-96): published = SeoArticle::PUBLISHED_STATUSES; drafts
 * (mostly unpublished Content Project work) are counted separately and never added to the website total.
 * A domain that cannot be read is reported as unavailable, never as 0.
 */
final class SiteInventoryHandler
{
    public function counts(BusinessCapabilityRequest $request): AgentResponse
    {
        $key = 'biz.site.counts';
        $language = $request->dataLanguage !== null && $request->dataLanguage !== '' && $request->dataLanguage !== 'all' ? $request->dataLanguage : null;
        $variants = $language !== null ? [$language] : null;
        $summary = [];
        $notes = [];
        $read = 0;

        try {
            $base = fn () => SeoArticle::query()->where('site_id', $request->siteId)->where('status', '!=', 'trash')
                ->when($language !== null, static fn ($q) => $q->where('language', $language));
            $published = (clone $base())->whereIn('status', SeoArticle::PUBLISHED_STATUSES);
            $summary['website_articles'] = (clone $published)->count();
            $summary['website_category_pages'] = ArticleContentClassification::scopeIsTerm(clone $published, true)->count();
            $drafts = (clone $base())->whereNotIn('status', SeoArticle::PUBLISHED_STATUSES);
            $summary['unpublished_articles'] = (clone $drafts)->count();
            $summary['unpublished_in_content_projects'] = SeoProjectTask::query()
                ->whereIn('article_id', (clone $drafts)->select('id')->toBase())
                ->distinct()->count('article_id');
            $read++;
        } catch (\Throwable $e) {
            report($e);
            $notes[] = 'Không đọc được số bài viết lúc này.';
        }

        try {
            $summary['keywords'] = app(KeywordUiInventoryQuery::class)->count($request->siteId, $variants);
            $read++;
        } catch (\Throwable $e) {
            report($e);
            $notes[] = 'Không đọc được số từ khóa lúc này.';
        }

        try {
            $stats = app(KeywordTopicAssignmentStats::class)->forSite($request->siteId, $variants);
            $summary['topics'] = (int) ($stats['topic_count'] ?? 0);
            $summary['keywords_with_topic'] = (int) ($stats['assigned'] ?? 0);
            $summary['keywords_without_topic'] = (int) ($stats['unassigned'] ?? 0);
            $read++;
        } catch (\Throwable $e) {
            report($e);
            $notes[] = 'Không đọc được số chủ đề lúc này.';
        }

        if ($read === 0) {
            return BusinessAnswer::notice($key, BusinessAnswer::UNAVAILABLE, 'Không đọc được số liệu tổng của website lúc này.', 'SiteInventoryHandler');
        }

        $answer = BusinessAnswer::make($key, BusinessAnswer::OK, 'Tổng quan số lượng của website', 'SiteInventoryHandler::counts')
            ->summary($summary);
        foreach ($notes as $note) {
            $answer->line($note);
        }
        if (isset($summary['website_articles'])) {
            $answer->note('Bài viết = bài đang đăng trên website (gồm trang danh mục). Bản nháp, kể cả bài đang làm trong Content Project, được đếm riêng và không tính vào tổng website.');
        }
        if (isset($summary['topics'])) {
            $answer->note('Chủ đề = Topic của Keyword Workspace (không phải Topic Group ngữ nghĩa).');
        }
        if ($language !== null) {
            $answer->note('Phạm vi ngôn ngữ dữ liệu: '.$language.'.');
        }

        return $answer->toResponse();
    }
}
