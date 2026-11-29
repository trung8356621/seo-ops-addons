<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\LanguageRepair;

use Illuminate\Support\Facades\DB;

/** Read-only BLR-A queue policy. Batch creation/dispatch belongs to BLR-B. */
final class LanguageRepairQueueService
{
    public function threshold(): int
    {
        return max(1, (int) config('language-repair.batch_threshold', 6));
    }

    public function isEligible(int $pendingIssueCount, bool $manualForce = false): bool
    {
        return $manualForce || $pendingIssueCount >= $this->threshold();
    }

    /** @return list<array<string, mixed>> */
    public function pendingGroups(): array
    {
        return DB::connection('omi_seo_ai')
            ->table('seo_article_language_issues')
            ->select([
                'target_language',
                'routing_owner_type',
                'routing_owner_id',
                'security_scope',
                DB::raw('COUNT(*) as pending_issue_count'),
                DB::raw('COUNT(DISTINCT article_id) as article_count'),
            ])
            ->where('status', 'pending')
            ->where('confidence', 'high')
            ->groupBy('target_language', 'routing_owner_type', 'routing_owner_id', 'security_scope')
            ->get()
            ->map(function (object $row): array {
                $count = (int) $row->pending_issue_count;

                return [
                    'target_language' => (string) $row->target_language,
                    'routing_owner_type' => (string) $row->routing_owner_type,
                    'routing_owner_id' => $row->routing_owner_id !== null ? (int) $row->routing_owner_id : null,
                    'security_scope' => (string) $row->security_scope,
                    'pending_issue_count' => $count,
                    'article_count' => (int) $row->article_count,
                    'eligible' => $this->isEligible($count),
                ];
            })
            ->all();
    }
}
