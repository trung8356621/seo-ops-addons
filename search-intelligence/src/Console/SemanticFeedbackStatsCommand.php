<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\Feedback\SemanticBehaviorScorer;
use Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\Feedback\SemanticFeedbackRecorder;

/**
 * Semantic Behavioral Learning V1 — read-only statistics for the one-month evaluation.
 *
 *   php artisan semantic-feedback:stats [--site=3] [--days=30] [--top=20] [--article=14480] [--json]
 *
 * Counts are CURRENT states (one per article and object), not raw clicks: an undone dismiss is not counted.
 */
final class SemanticFeedbackStatsCommand extends Command
{
    protected $signature = 'semantic-feedback:stats
        {--site= : Limit to one site id}
        {--days=30 : Window for batch / signal activity}
        {--top=20 : Rows in the top-evidence table}
        {--article= : Show one article\'s local feedback}
        {--json : Machine-readable output}';

    protected $description = 'Semantic Behavioral Learning: feedback totals, evidence distribution, shadow scores, batch health';

    private const C = 'omi_seo_ai';

    public function handle(): int
    {
        if (! SemanticFeedbackRecorder::available()) {
            $this->error('seo_semantic_feedback_* tables are missing (run migrations).');

            return self::FAILURE;
        }
        $site = $this->option('site') !== null ? (int) $this->option('site') : null;
        $days = max(1, (int) $this->option('days'));
        $since = now()->subDays($days);
        $db = DB::connection(self::C);
        $scoped = static fn ($q, string $col = 's.site_id') => $site !== null ? $q->where($col, $site) : $q;

        // Current states by kind / state at the level that counts each decision once.
        $states = $scoped($db->table('seo_semantic_feedback_evidence as e')->join('seo_semantic_feedback_stats as s', 's.id', '=', 'e.stat_id'))
            ->where(static function ($q): void {
                $q->where(static fn ($w) => $w->whereIn('s.kind', ['tag_context', 'tag_phrase'])->where('s.context_key', 'like', 'a:%'))
                    ->orWhere(static fn ($w) => $w->where('s.kind', 'anchor_target')->where('s.context_key', '*'));
            })
            ->groupBy('s.kind', 'e.state')->selectRaw('s.kind, e.state, count(*) as n')->get();
        $count = static function (string $kind, string $state) use ($states): int {
            foreach ($states as $row) {
                if ($row->kind === $kind && $row->state === $state) {
                    return (int) $row->n;
                }
            }

            return 0;
        };
        $min = max(1, (int) config('semantic_tags.behavior_min_evidence', 3));
        $learning = $scoped($db->table('seo_semantic_feedback_stats as s'))->where('s.context_key', 'not like', 'a:%');
        $eligible = (clone $learning)->where('s.evidence_articles', '>=', $min)->groupBy('s.kind')->selectRaw('s.kind, count(*) as n')->pluck('n', 'kind');
        $distribution = (clone $learning)->where('s.evidence_articles', '>', 0)
            ->selectRaw("s.kind, case when s.context_key like 'f:%' then 'focus' when s.context_key like 'g:%' then 'group' when s.context_key = 'tag' then 'tag' else 'site' end as level,
                case when s.evidence_articles = 1 then '1' when s.evidence_articles = 2 then '2' when s.evidence_articles <= 4 then '3-4'
                     when s.evidence_articles <= 9 then '5-9' else '10+' end as bucket, count(*) as n")
            ->groupBy('s.kind', 'level', 'bucket')->orderBy('s.kind')->get();
        $batches = $scoped($db->table('seo_semantic_feedback_batches as b'), 'b.site_id')->where('b.created_at', '>=', $since)
            ->selectRaw('count(*) as batches, coalesce(sum(events_total),0) as events, coalesce(sum(events_applied),0) as applied,
                coalesce(sum(events_unchanged),0) as unchanged, coalesce(sum(events_rejected),0) as rejected,
                coalesce(sum(replays),0) as replays, sum(case when client_attempt > 1 then 1 else 0 end) as retried,
                sum(case when events_rejected > 0 then 1 else 0 end) as with_rejects')->first();
        $top = (clone $learning)->where('s.evidence_articles', '>', 0)->orderByDesc('s.evidence_articles')->orderByDesc('s.events')
            ->limit(max(1, (int) $this->option('top')))
            ->get(['s.kind', 's.context_key', 's.subject_label', 's.object_key', 's.object_label', 's.positive', 's.negative', 's.evidence_articles']);

        $report = [
            'feedback_enabled' => (bool) config('semantic_tags.feedback_enabled', false),
            'behavior_mode' => SemanticBehaviorScorer::mode(),
            'site' => $site,
            'window_days' => $days,
            'totals' => [
                'tags_dismissed' => $count('tag_context', 'dismissed'),
                'custom_tags' => $count('tag_context', 'custom'),
                'tags_used_in_saved_links' => $count('tag_context', 'linked'),
                'phrases_added' => $count('tag_phrase', 'pos'),
                'phrases_removed' => $count('tag_phrase', 'neg'),
                'phrases_in_saved_links' => $count('tag_phrase', 'linked'),
                'links_confirmed' => $count('anchor_target', 'linked'),
                'targets_replaced' => $count('anchor_target', 'replaced'),
                'links_removed' => $count('anchor_target', 'removed'),
            ],
            'signals_in_window' => (int) $scoped($db->table('seo_semantic_feedback_stats as s'))->where('s.last_signal_at', '>=', $since)
                ->where(static fn ($q) => $q->where('s.positive', '>', 0)->orWhere('s.negative', '>', 0))->count(),
            'eligible_for_adjustment' => ['min_evidence' => $min] + $eligible->map(static fn ($n): int => (int) $n)->all(),
            'evidence_distribution' => $distribution->map(static fn ($r): array => ['kind' => $r->kind, 'level' => $r->level, 'articles' => $r->bucket, 'stats' => (int) $r->n])->all(),
            'batches' => array_map('intval', (array) $batches),
            'top' => $top->map(static function ($r): array {
                $score = SemanticBehaviorScorer::score((float) $r->positive, (float) $r->negative, (int) $r->evidence_articles, $r->context_key === '*' ? 0.5 : 1.0);

                return ['kind' => $r->kind, 'context' => $r->context_key, 'subject' => $r->subject_label,
                    'object' => $r->object_label !== '' ? $r->object_label : $r->object_key,
                    'positive' => (float) $r->positive, 'negative' => (float) $r->negative] + $score;
            })->all(),
        ];
        if ($this->option('article') !== null) {
            $articleId = (int) $this->option('article');
            $report['article'] = [
                'id' => $articleId,
                'rows' => $db->table('seo_semantic_feedback_evidence as e')->join('seo_semantic_feedback_stats as s', 's.id', '=', 'e.stat_id')
                    ->where('e.article_id', $articleId)->orderBy('s.kind')->orderBy('s.context_key')
                    ->get(['s.kind', 's.context_key', 's.subject_label', 's.object_key', 's.object_label', 'e.state', 'e.positive', 'e.negative', 's.evidence_articles'])
                    ->map(static fn ($r): array => (array) $r)->all(),
                'batches' => $db->table('seo_semantic_feedback_batches')->where('article_id', $articleId)->orderBy('id')
                    ->get(['batch_id', 'events_total', 'events_applied', 'events_unchanged', 'events_rejected', 'client_attempt', 'replays', 'rejected_reasons'])
                    ->map(static fn ($r): array => (array) $r)->all(),
            ];
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }
        $this->info(sprintf('Feedback collection: %s · behavior ranking: %s · window: %d days%s',
            $report['feedback_enabled'] ? 'ON' : 'OFF', $report['behavior_mode'], $days, $site !== null ? ' · site '.$site : ''));
        $this->table(['metric', 'current'], collect($report['totals'])->map(static fn ($v, $k): array => [$k, $v])->values()->all());
        $this->table(['batches', 'events', 'applied', 'unchanged', 'rejected', 'replays', 'retried', 'with_rejects'], [array_values($report['batches'])]);
        $this->line('Eligible for adjustment (≥ '.$min.' articles): '.json_encode($report['eligible_for_adjustment']));
        $this->table(['kind', 'level', 'articles', 'stats'], $report['evidence_distribution']);
        $this->table(['kind', 'context', 'subject', 'object', 'P', 'N', 'n', 'behavioral', 'confidence', 'adjustment'],
            array_map(static fn (array $r): array => [$r['kind'], $r['context'], $r['subject'], $r['object'], $r['positive'], $r['negative'], $r['evidence'], $r['behavioral'], $r['confidence'], $r['adjustment']], $report['top']));
        if (isset($report['article'])) {
            $this->line('Article '.$report['article']['id'].':');
            $this->table(['kind', 'context', 'subject', 'object', 'object_label', 'state', 'P', 'N', 'n'], array_map('array_values', $report['article']['rows']));
            $this->table(['batch', 'events', 'applied', 'unchanged', 'rejected', 'attempt', 'replays', 'reasons'], array_map('array_values', $report['article']['batches']));
        }

        return self::SUCCESS;
    }
}
