<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Console;

use Illuminate\Console\Command;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\LanguageRepair\ArticleLanguageIssueScanService;

final class RescanArticleLanguageIssuesCommand extends Command
{
    protected $signature = 'content:language-issues:rescan
        {--article= : Scan one Article ID}
        {--site= : Limit scan to one Site ID}
        {--limit=100 : Maximum number of articles}';

    protected $description = 'Rescan persisted article bodies into the BLR-A language issue queue (no AI calls).';

    public function handle(ArticleLanguageIssueScanService $scanner): int
    {
        $query = SeoArticle::query()->whereNotNull('body')->where('body', '!=', '');
        if ((int) $this->option('article') > 0) {
            $query->whereKey((int) $this->option('article'));
        }
        if ((int) $this->option('site') > 0) {
            $query->where('site_id', (int) $this->option('site'));
        }

        $limit = max(1, min(1000, (int) $this->option('limit')));
        $scanned = 0;
        $issues = 0;
        $failures = 0;
        foreach ($query->orderBy('id')->limit($limit)->get() as $article) {
            try {
                $result = $scanner->scan($article, (string) $article->body, ['source' => 'manual_rescan']);
                $scanned += $result['scanned'] ? 1 : 0;
                $issues += $result['issue_count'];
            } catch (\Throwable $exception) {
                $failures++;
                report($exception);
                $this->error('Article #'.$article->getKey().': '.$exception->getMessage());
            }
        }

        $this->info(sprintf('Scanned %d article(s); detected %d issue block(s); failures %d.', $scanned, $issues, $failures));

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
