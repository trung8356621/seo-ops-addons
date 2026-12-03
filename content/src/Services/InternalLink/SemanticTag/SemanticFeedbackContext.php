<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\InternalLink\SemanticTag;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Throwable;

/**
 * Learning scope of a source article, derived server-side from data that already exists (never from the client):
 * - "f:<focus keyword key>"  the article's SEO focus keyword (article_meta seo_focus_keyword);
 * - "g:<group id>"           Keyword Groups (Topic Core) the focus keyword belongs to, at most 3;
 * - "a:<article id>"         article-local memory (this article's own decisions; never scored elsewhere).
 * No new topic classification. An article without focus keyword / group only gets local memory: its feedback is
 * still stored as evidence, but it does not move ranking of other articles.
 */
final class SemanticFeedbackContext
{
    private const CONNECTION = 'omi_seo_ai';

    private const MAX_GROUPS = 3;

    /** @var array<int, array{focus: string, contexts: list<string>, local: string}> */
    private array $memo = [];

    /**
     * @return array{focus: string, contexts: list<string>, local: string}
     */
    public function forArticle(SeoArticle $article, int $siteId, string $language): array
    {
        $id = (int) $article->id;
        if (isset($this->memo[$id])) {
            return $this->memo[$id];
        }
        $out = ['focus' => '', 'contexts' => [], 'local' => 'a:'.$id];
        try {
            $db = DB::connection(self::CONNECTION);
            $focus = trim((string) $db->table('article_meta')->where('article_id', $id)
                ->where('meta_key', 'seo_focus_keyword')->orderByDesc('id')->value('meta_value'));
            $focusKey = mb_substr(SemanticTagText::key($focus), 0, 180);
            if ($focusKey !== '') {
                $out['focus'] = $focusKey;
                $out['contexts'][] = 'f:'.$focusKey;
                if ($siteId > 0 && Schema::connection(self::CONNECTION)->hasTable('seo_keyword_group_keywords')) {
                    $keywordId = (int) $db->table('keywords')->where('phrase', $focus)->value('id');
                    if ($keywordId > 0) {
                        $groups = $db->table('seo_keyword_group_keywords')->where('site_id', $siteId)
                            ->where('keyword_id', $keywordId)->whereIn('language', [$language, ''])
                            ->orderBy('group_id')->limit(self::MAX_GROUPS)->pluck('group_id');
                        foreach ($groups as $group) {
                            $out['contexts'][] = 'g:'.(int) $group;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
        $out['contexts'] = array_values(array_unique($out['contexts']));

        return $this->memo[$id] = $out;
    }
}
