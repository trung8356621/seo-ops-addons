<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Services\PlanV2\PlanV2AssessmentService;

/**
 * Manages the independent OUTDATED System Tag in seo_object_assessments + keyword_meta.
 * Never deletes keywords, never quarantines, never touches historical articles.
 */
final class OutdatedKeywordService
{
    public const TAG = 'OUTDATED';

    private const C = 'omi_seo_ai';

    public function __construct(
        private readonly PlanV2AssessmentService $assessments = new PlanV2AssessmentService,
        private readonly GrowthScopeService $scope = new GrowthScopeService,
    ) {}

    public static function metaKey(int $siteId): string
    {
        return "site_{$siteId}_outdated_tag";
    }

    /**
     * @param  array{reason?: string, evidence?: array<string, mixed>, detection_source?: string, detected_at?: string}  $detection
     * @return array{applied: bool, system_tags: list<string>, metadata: array<string, mixed>}
     */
    public function applyTag(int $siteId, int $keywordId, array $detection, ?int $actorId = null): array
    {
        $now = now();
        $at = (string) ($detection['detected_at'] ?? $now->toIso8601String());
        $metadata = [
            'tag' => self::TAG,
            'active' => true,
            'reason' => (string) ($detection['reason'] ?? 'Từ khóa có yếu tố thời gian đã hết hiệu lực.'),
            'evidence' => $detection['evidence'] ?? [],
            'detection_source' => (string) ($detection['detection_source'] ?? OutdatedKeywordDetector::DETECTION_SOURCE),
            'detected_at' => $at,
            'applied_by' => $actorId,
        ];

        $tags = [self::TAG];
        if (PlanV2AssessmentService::ready()) {
            $current = $this->currentSystemTags($siteId, $keywordId);
            $tags = array_values(array_unique(array_merge($current, [self::TAG])));
            $this->assessments->record($siteId, 'keyword:'.$keywordId, ['system_tags' => $tags], [
                'plan_ref' => 'outdated:site:'.$siteId,
                'group_key' => $metadata['detection_source'],
                'actor_id' => $actorId,
            ]);
        }

        if (Schema::connection(self::C)->hasTable('keyword_meta')) {
            DB::connection(self::C)->table('keyword_meta')->updateOrInsert(
                ['keyword_id' => $keywordId, 'meta_key' => self::metaKey($siteId)],
                ['meta_value' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => $now, 'created_at' => $now]
            );
        }

        $this->scope->forget($siteId);

        return ['applied' => true, 'system_tags' => $tags, 'metadata' => $metadata];
    }

    /**
     * Supersedes OUTDATED from seo_object_assessments (preserving any other System Tags like CASE_STUDY)
     * so the Keyword returns to normal Growth / Idea / Content Planning workflows.
     *
     * @return array{removed: bool, remaining_tags: list<string>}
     */
    public function removeTag(int $siteId, int $keywordId, ?int $actorId = null): array
    {
        $db = DB::connection(self::C);
        $now = now();
        $removed = false;
        $remaining = [];

        if (PlanV2AssessmentService::ready()) {
            $db->transaction(function () use ($db, $siteId, $keywordId, $actorId, $now, &$removed, &$remaining): void {
                $rows = $db->table('seo_object_assessments')
                    ->where('site_id', $siteId)
                    ->where('object_type', 'keyword')
                    ->where('object_id', $keywordId)
                    ->where('field', 'system_tags')
                    ->whereNull('superseded_at')
                    ->lockForUpdate()
                    ->get(['id', 'value', 'data_language', 'source', 'plan_ref', 'group_key']);

                foreach ($rows as $row) {
                    $tags = json_decode((string) $row->value, true);
                    if (! is_array($tags) || ! in_array(self::TAG, $tags, true)) {
                        continue;
                    }
                    $removed = true;
                    $db->table('seo_object_assessments')->where('id', $row->id)->update(['superseded_at' => $now, 'updated_at' => $now]);
                    $remaining = array_values(array_filter($tags, static fn ($t): bool => $t !== self::TAG));
                    if ($remaining !== []) {
                        $db->table('seo_object_assessments')->insert([
                            'site_id' => $siteId,
                            'object_type' => 'keyword',
                            'object_id' => $keywordId,
                            'field' => 'system_tags',
                            'value' => json_encode($remaining, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                            'data_language' => $row->data_language,
                            'source' => PlanV2AssessmentService::SOURCE_PLAN,
                            'plan_ref' => $row->plan_ref,
                            'group_key' => $row->group_key,
                            'created_by' => $actorId,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }
            });
        }

        if (Schema::connection(self::C)->hasTable('keyword_meta')) {
            $existing = $db->table('keyword_meta')->where('keyword_id', $keywordId)->where('meta_key', self::metaKey($siteId))->value('meta_value');
            $decoded = $existing ? (json_decode((string) $existing, true) ?: []) : [];
            $decoded['active'] = false;
            $decoded['removed_at'] = $now->toIso8601String();
            $decoded['removed_by'] = $actorId;
            $db->table('keyword_meta')->updateOrInsert(
                ['keyword_id' => $keywordId, 'meta_key' => self::metaKey($siteId)],
                ['meta_value' => json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => $now, 'created_at' => $now]
            );
        }

        $this->scope->forget($siteId);

        return ['removed' => $removed, 'remaining_tags' => $remaining];
    }

    /** @return array<string, mixed>|null */
    public function metadata(int $siteId, int $keywordId): ?array
    {
        if (! in_array($keywordId, $this->scope->outdatedKeywordIds($siteId), true)) {
            return null;
        }
        $raw = Schema::connection(self::C)->hasTable('keyword_meta')
            ? DB::connection(self::C)->table('keyword_meta')->where('keyword_id', $keywordId)->where('meta_key', self::metaKey($siteId))->value('meta_value')
            : null;
        $decoded = $raw ? json_decode((string) $raw, true) : null;

        return is_array($decoded) ? $decoded : [
            'tag' => self::TAG,
            'active' => true,
            'reason' => 'Từ khóa đang gắn System Tag OUTDATED (hết hiệu lực theo thời gian).',
        ];
    }

    /** @return list<string> */
    private function currentSystemTags(int $siteId, int $keywordId): array
    {
        $out = [];
        foreach (DB::connection(self::C)->table('seo_object_assessments')
            ->where('site_id', $siteId)
            ->where('object_type', 'keyword')
            ->where('object_id', $keywordId)
            ->where('field', 'system_tags')
            ->whereNull('superseded_at')
            ->pluck('value') as $raw) {
            $decoded = json_decode((string) $raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $t) {
                    $out[] = (string) $t;
                }
            }
        }

        return array_values(array_unique($out));
    }
}
