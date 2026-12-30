<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Console;

use Illuminate\Console\Command;
use Omnichannel\Addons\Content\Models\SeoArticleRelease;
use Omnichannel\Addons\Content\Services\Releases\ArticleLearningTrail;

/** Read only: what was kept of each AI article, from the brief to the approved version. */
final class ArticleLearningTrailCommand extends Command
{
    protected $signature = 'seo:article-learning-trail
        {--article=* : Article ids; without them, the articles the AI wrote most recently}
        {--since= : Only AI texts from this date (Y-m-d)}
        {--limit=30 : How many articles}
        {--json : Everything, with the changed text, as JSON}';

    protected $description = 'Read back AI originals, staff versions, decisions and their differences';

    public function handle(ArticleLearningTrail $trail): int
    {
        $ids = array_values(array_filter(array_map('intval', (array) $this->option('article'))));
        if ($ids === []) {
            $ids = SeoArticleRelease::query()->where('kind', SeoArticleRelease::AI_WRITE)
                ->when($this->option('since'), static fn ($q, $since) => $q->where('created_at', '>=', $since))
                ->groupBy('article_id')->orderByRaw('max(id) desc')->limit(max(1, (int) $this->option('limit')))->pluck('article_id')->map(static fn ($id): int => (int) $id)->all();
        }
        $rounds = array_merge([], ...array_map($trail->of(...), $ids));
        if ($this->option('json')) {
            $this->line((string) json_encode($rounds, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }
        $this->table(['Bài', 'Task', 'Loại', 'Model', 'Số bản', 'Quyết định', 'Từ (AI → cuối)', 'Đoạn bỏ/thêm', 'Trường đổi', 'Còn thiếu'], array_map(static fn (array $r): array => [
            $r['article_id'], $r['task_id'], $r['work'] ?? '—', $r['ai']['model'] ?? '—', count($r['versions']),
            implode(', ', array_column($r['decisions'], 'action')) ?: '—', implode(' → ', $r['changes']['words']),
            count($r['changes']['removed']).'/'.count($r['changes']['added']), implode(', ', $r['changes']['fields']) ?: '—', implode(', ', $r['missing']) ?: '—',
        ], $rounds));

        return self::SUCCESS;
    }
}
