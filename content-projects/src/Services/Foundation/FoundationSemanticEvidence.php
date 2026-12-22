<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Loads what FoundationSemanticCheck compares a proposal with, once per run: Website Topics, active Canonical Tags,
 * the active Industry Match, the website's Keywords and page titles. Read-only; no AI, no external call.
 */
final class FoundationSemanticEvidence
{
    private const C = 'omi_seo_ai';

    private const TITLES = 5000;

    public function forRun(int $siteId, string $runRef): FoundationSemanticCheck
    {
        $db = DB::connection(self::C);
        $topics = $db->table('seo_topics')->where('site_id', $siteId)->pluck('name', 'id')->map(static fn ($v): string => (string) $v)->all();
        $topicTags = [];
        $labels = [];
        if (RangeTagService::ready()) {
            foreach ($db->table('seo_range_tag_topics as tt')->join('seo_range_tags as t', 't.id', '=', 'tt.tag_id')->where('tt.topic_kind', 'website')->where('tt.site_id', $siteId)
                ->where('t.state', RangeTagService::STATE_ACTIVE)->get(['tt.topic_id', 't.id', 't.label']) as $r) {
                $topicTags[(int) $r->topic_id][(int) $r->id] = (string) $r->label;
                $labels[] = (string) $r->label;
            }
        }
        $match = $this->match($siteId);
        $phrases = $db->table('seo_foundation_ledger as l')->join('keywords as k', 'k.id', '=', 'l.keyword_id')->where('l.run_ref', $runRef)->where('l.site_id', $siteId)->pluck('k.phrase', 'k.id')->all();
        $titles = $db->table('articles')->where('site_id', $siteId)->whereNull('deleted_at')->orderByDesc('id')->limit(self::TITLES)->pluck('title')->all();
        $text = new KeywordTextRepair([...array_values($phrases), ...$titles], [...array_values($topics), ...$labels, ...self::names($match)]);

        return new FoundationSemanticCheck($topics, $topicTags, $match, $text, $this->settled($siteId, $runRef, $phrases));
    }

    /**
     * Keywords whose Topic is already settled: the current Topic, or one approved in this run. A damaged copy of the
     * same text follows them instead of being judged on its own.
     *
     * @param  array<int, string>  $phrases
     * @return array<string, array{ref: string, topic_id: int}>
     */
    private function settled(int $siteId, string $runRef, array $phrases): array
    {
        $db = DB::connection(self::C);
        $topicOf = $db->table('seo_topic_keywords')->where('site_id', $siteId)->pluck('topic_id', 'keyword_id')->all();
        foreach ($db->table('seo_foundation_ledger')->where('run_ref', $runRef)->where('site_id', $siteId)->whereIn('state', ['approved', 'applied'])->where('decision', 'keep')->get(['keyword_id', 'proposal']) as $r) {
            $p = json_decode((string) $r->proposal, true) ?: [];
            if (FoundationReviewModel::isTopicRef($p['topic_ref'] ?? null)) {
                $topicOf[(int) $r->keyword_id] = (int) substr((string) $p['topic_ref'], 6);
            }
        }
        $out = [];
        foreach ($phrases as $id => $phrase) {
            if ((int) ($topicOf[$id] ?? 0) > 0) {
                $out[implode(' ', KeywordTextRepair::tokens((string) $phrase))] ??= ['ref' => 'keyword:'.(int) $id, 'topic_id' => (int) $topicOf[$id]];
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null null = not available, the check then works with what is left */
    private function match(int $siteId): ?array
    {
        try {
            $m = app(IndustryContextNativeService::class)->activeMatchForSite($siteId);

            return is_array($m) ? $m : null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** @return list<string> every canonical name and alias of the Match */
    public static function names(?array $match): array
    {
        $out = [];
        foreach ([...array_values((array) ($match['taxonomy'] ?? [])), ...array_values((array) ($match['topic_rules'] ?? [])), $match['aliases'] ?? []] as $rows) {
            foreach ((array) $rows as $r) {
                if (is_array($r)) {
                    array_push($out, (string) ($r['canonical'] ?? ''), ...array_map('strval', (array) ($r['aliases'] ?? [])));
                }
            }
        }

        return array_values(array_filter($out, static fn (string $v): bool => trim($v) !== ''));
    }
}
