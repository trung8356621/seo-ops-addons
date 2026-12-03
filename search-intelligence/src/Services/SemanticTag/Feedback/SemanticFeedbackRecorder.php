<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\Feedback;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Write side of Semantic Behavioral Learning V1.
 *
 * Callers pass VALIDATED signals (article permission, site + language, normalized identities, verified saved
 * links). This class only keeps the statistics consistent:
 * - one evidence row per (stat, article) holding the article's CURRENT contribution (replace, never add);
 * - stat aggregates updated with the delta inside one transaction, rows locked in a stable order;
 * - batch ids are unique per site: a replayed batch (client retry) changes nothing and is only counted.
 */
final class SemanticFeedbackRecorder
{
    private const CONNECTION = 'omi_seo_ai';

    public const MAX_KEY = 191;

    public static function available(): bool
    {
        try {
            return Schema::connection(self::CONNECTION)->hasTable('seo_semantic_feedback_stats');
        } catch (\Throwable) {
            return false;
        }
    }

    public static function identity(int $siteId, string $language, string $kind, string $context, string $subject, string $object): string
    {
        return sha1(implode("\x1f", [$siteId, $language, $kind, $context, $subject, $object]));
    }

    /**
     * @param  list<array{kind: string, state: string, subject_key: string, subject_label?: string, object_key?: string, object_label?: string, contexts: list<string>}>  $signals
     * @param  list<string>  $rejectedReasons
     * @return array{replay: bool, applied: int, unchanged: int, rejected: int}
     */
    public function recordBatch(
        int $siteId,
        string $language,
        int $articleId,
        ?int $userId,
        string $batchId,
        int $attempt,
        array $signals,
        int $rejected = 0,
        array $rejectedReasons = [],
    ): array {
        $batchId = mb_substr(trim($batchId), 0, 64);
        if ($siteId <= 0 || $articleId <= 0 || $batchId === '') {
            throw new InvalidArgumentException('site, article and batch id are required');
        }
        $db = DB::connection(self::CONNECTION);

        try {
            return $db->transaction(function () use ($db, $siteId, $language, $articleId, $userId, $batchId, $attempt, $signals, $rejected, $rejectedReasons): array {
                $now = now();
                $db->table('seo_semantic_feedback_batches')->insert([
                    'site_id' => $siteId,
                    'batch_id' => $batchId,
                    'article_id' => $articleId,
                    'user_id' => $userId,
                    'events_total' => min(65535, count($signals) + $rejected),
                    'events_rejected' => min(65535, $rejected),
                    'client_attempt' => max(1, min(65535, $attempt)),
                    'rejected_reasons' => mb_substr(implode(',', array_unique($rejectedReasons)), 0, 191),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $result = $this->applyInTransaction($siteId, $language, $articleId, $userId, $signals);
                $db->table('seo_semantic_feedback_batches')->where('site_id', $siteId)->where('batch_id', $batchId)
                    ->update(['events_applied' => min(65535, $result['applied']), 'events_unchanged' => min(65535, $result['unchanged'])]);

                return ['replay' => false, 'rejected' => $rejected] + $result;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // Same batch already stored (retry after a lost response / concurrent duplicate): count, change nothing.
            $db->table('seo_semantic_feedback_batches')->where('site_id', $siteId)->where('batch_id', $batchId)
                ->update(['replays' => $db->raw('replays + 1'), 'client_attempt' => max(1, min(65535, $attempt)), 'updated_at' => now()]);

            return ['replay' => true, 'applied' => 0, 'unchanged' => 0, 'rejected' => 0];
        }
    }

    /**
     * Server-originated signals (e.g. confirm gate after a saved link). Idempotent by state.
     *
     * @param  list<array{kind: string, state: string, subject_key: string, subject_label?: string, object_key?: string, object_label?: string, contexts: list<string>}>  $signals
     * @return array{applied: int, unchanged: int}
     */
    public function apply(int $siteId, string $language, int $articleId, ?int $userId, array $signals): array
    {
        if ($siteId <= 0 || $articleId <= 0) {
            throw new InvalidArgumentException('site and article are required');
        }

        return DB::connection(self::CONNECTION)->transaction(
            fn (): array => $this->applyInTransaction($siteId, $language, $articleId, $userId, $signals),
            3,
        );
    }

    /**
     * Remove every contribution of one article and recompute the touched stats (TEST cleanup, GDPR-style purge).
     * Shared knowledge (keywords, tags, memberships) is never touched.
     *
     * @return array{evidence_removed: int, stats_recomputed: int}
     */
    public function purgeArticle(int $articleId): array
    {
        $db = DB::connection(self::CONNECTION);

        return $db->transaction(function () use ($db, $articleId): array {
            $statIds = $db->table('seo_semantic_feedback_evidence')->where('article_id', $articleId)->pluck('stat_id')
                ->map(static fn ($id): int => (int) $id)->unique()->sort()->values()->all();
            $removed = $db->table('seo_semantic_feedback_evidence')->where('article_id', $articleId)->delete();
            foreach ($statIds as $statId) {
                $this->recompute($statId);
            }
            $db->table('seo_semantic_feedback_stats')->whereIn('id', $statIds ?: [0])->where('evidence_articles', 0)->delete();
            $db->table('seo_semantic_feedback_batches')->where('article_id', $articleId)->delete();

            return ['evidence_removed' => (int) $removed, 'stats_recomputed' => count($statIds)];
        }, 3);
    }

    /** Rebuild one stat aggregate from its evidence rows (repair / purge). */
    public function recompute(int $statId): void
    {
        $db = DB::connection(self::CONNECTION);
        $agg = $db->table('seo_semantic_feedback_evidence')->where('stat_id', $statId)
            ->selectRaw('coalesce(sum(positive),0) as p, coalesce(sum(negative),0) as n, sum(case when positive > 0 or negative > 0 then 1 else 0 end) as a')
            ->first();
        $db->table('seo_semantic_feedback_stats')->where('id', $statId)->update([
            'positive' => round((float) ($agg->p ?? 0), 3),
            'negative' => round((float) ($agg->n ?? 0), 3),
            'evidence_articles' => (int) ($agg->a ?? 0),
            'updated_at' => now(),
        ]);
    }

    /** Batches older than $days are only observability; stats / evidence are kept. */
    public function pruneBatches(int $days): int
    {
        return DB::connection(self::CONNECTION)->table('seo_semantic_feedback_batches')
            ->where('created_at', '<', now()->subDays(max(1, $days)))->delete();
    }

    /**
     * Drop aggregates left empty by retracts (restore, undo after flush, withdrawn link). Only rows idle for
     * $minAgeMinutes are removed, so a concurrent batch is not racing the delete.
     */
    public function pruneEmptyStats(int $minAgeMinutes = 1440): int
    {
        return DB::connection(self::CONNECTION)->table('seo_semantic_feedback_stats as s')
            ->where('s.evidence_articles', 0)->where('s.positive', 0)->where('s.negative', 0)
            ->where('s.updated_at', '<=', now()->subMinutes(max(0, $minAgeMinutes)))
            ->whereNotExists(static function ($q): void {
                $q->selectRaw('1')->from('seo_semantic_feedback_evidence as e')->whereColumn('e.stat_id', 's.id');
            })
            ->delete();
    }

    /**
     * @param  list<array<string, mixed>>  $signals
     * @return array{applied: int, unchanged: int}
     */
    private function applyInTransaction(int $siteId, string $language, int $articleId, ?int $userId, array $signals): array
    {
        $rows = [];
        foreach ($signals as $signal) {
            $kind = (string) ($signal['kind'] ?? '');
            $state = (string) ($signal['state'] ?? '');
            $subject = mb_substr((string) ($signal['subject_key'] ?? ''), 0, self::MAX_KEY);
            $object = mb_substr((string) ($signal['object_key'] ?? ''), 0, self::MAX_KEY);
            if ($subject === '' || ! SemanticFeedbackSignal::valid($kind, $state)) {
                continue;
            }
            foreach (array_unique((array) ($signal['contexts'] ?? [])) as $context) {
                $context = mb_substr((string) $context, 0, self::MAX_KEY);
                if ($context === '') {
                    continue;
                }
                $hash = self::identity($siteId, $language, $kind, $context, $subject, $object);
                // last state wins inside one batch for the same identity
                $rows[$hash] = [
                    'hash' => $hash, 'kind' => $kind, 'state' => $state, 'context' => $context,
                    'subject' => $subject, 'object' => $object,
                    'subject_label' => mb_substr((string) ($signal['subject_label'] ?? $subject), 0, self::MAX_KEY),
                    'object_label' => mb_substr((string) ($signal['object_label'] ?? $object), 0, self::MAX_KEY),
                ];
            }
        }
        ksort($rows); // stable lock order across concurrent batches

        $applied = 0;
        $unchanged = 0;
        foreach ($rows as $row) {
            $this->applyRow($siteId, $language, $articleId, $userId, $row) ? $applied++ : $unchanged++;
        }

        return ['applied' => $applied, 'unchanged' => $unchanged];
    }

    /**
     * @param  array{hash: string, kind: string, state: string, context: string, subject: string, object: string, subject_label: string, object_label: string}  $row
     */
    private function applyRow(int $siteId, string $language, int $articleId, ?int $userId, array $row): bool
    {
        $db = DB::connection(self::CONNECTION);
        $now = now();
        $stat = $db->table('seo_semantic_feedback_stats')->where('identity_hash', $row['hash'])->lockForUpdate()->first();
        $evidence = $stat !== null
            ? $db->table('seo_semantic_feedback_evidence')->where('stat_id', $stat->id)->where('article_id', $articleId)->lockForUpdate()->first()
            : null;
        $next = SemanticFeedbackSignal::resolve($row['kind'], $row['state'], $evidence !== null ? (string) $evidence->state : null);
        if ($next === null) {
            return false;
        }
        $oldPos = $evidence !== null ? (float) $evidence->positive : 0.0;
        $oldNeg = $evidence !== null ? (float) $evidence->negative : 0.0;
        $isNone = $next['positive'] == 0.0 && $next['negative'] == 0.0;
        if ($evidence === null && $isNone) {
            return false; // nothing to retract
        }
        if ($evidence !== null && (string) $evidence->state === $next['state']
            && abs($oldPos - $next['positive']) < 0.0005 && abs($oldNeg - $next['negative']) < 0.0005) {
            return false; // same state again (repeated click / replay)
        }

        if ($stat === null) {
            try {
                // nested transaction = savepoint: a unique race does not abort the outer transaction (PostgreSQL)
                $db->transaction(static fn () => $db->table('seo_semantic_feedback_stats')->insert([
                    'identity_hash' => $row['hash'],
                    'site_id' => $siteId,
                    'language' => $language,
                    'kind' => $row['kind'],
                    'context_key' => $row['context'],
                    'subject_key' => $row['subject'],
                    'object_key' => $row['object'],
                    'subject_label' => $row['subject_label'],
                    'object_label' => $row['object_label'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]));
            } catch (UniqueConstraintViolationException) {
                // concurrent writer created it; lock it below
            }
            $stat = $db->table('seo_semantic_feedback_stats')->where('identity_hash', $row['hash'])->lockForUpdate()->first();
        }
        $wasCounted = $oldPos > 0 || $oldNeg > 0;
        $nowCounted = ! $isNone;
        $db->table('seo_semantic_feedback_stats')->where('id', $stat->id)->update([
            'positive' => $db->raw('positive + '.sprintf('%.3F', $next['positive'] - $oldPos)),
            'negative' => $db->raw('negative + '.sprintf('%.3F', $next['negative'] - $oldNeg)),
            'evidence_articles' => $db->raw('evidence_articles + '.((int) $nowCounted - (int) $wasCounted)),
            'events' => $db->raw('events + 1'),
            'last_signal_at' => $now,
            'updated_at' => $now,
        ]);
        if ($isNone) {
            $db->table('seo_semantic_feedback_evidence')->where('id', $evidence->id)->delete();
        } elseif ($evidence !== null) {
            $db->table('seo_semantic_feedback_evidence')->where('id', $evidence->id)->update([
                'state' => $next['state'], 'positive' => $next['positive'], 'negative' => $next['negative'],
                'user_id' => $userId, 'updated_at' => $now,
            ]);
        } else {
            $db->table('seo_semantic_feedback_evidence')->insert([
                'stat_id' => $stat->id, 'site_id' => $siteId, 'article_id' => $articleId, 'user_id' => $userId,
                'state' => $next['state'], 'positive' => $next['positive'], 'negative' => $next['negative'],
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return true;
    }
}
