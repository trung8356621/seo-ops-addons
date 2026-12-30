<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\Releases;

use Illuminate\Support\Collection;
use Omnichannel\Addons\Content\Models\SeoArticleRelease;
use Omnichannel\Addons\Content\Models\SeoArticleReleaseEvent;
use Omnichannel\Addons\Content\Models\SeoArticleReview;

/**
 * Reads back what releases and reviews keep of an article, one round per AI text: what was asked, what the AI wrote,
 * what staff made of it, what was decided and by whom. It only reads: nothing here is stored, scored or sent.
 */
final class ArticleLearningTrail
{
    private const FIELDS = ['slug', 'meta_description', 'focus_keyword', 'faqs'];

    /** @return list<array<string, mixed>> oldest round first; empty when no AI text of this article was recorded */
    public function of(int $articleId): array
    {
        $releases = SeoArticleRelease::query()->where('article_id', $articleId)->orderBy('number')->get();
        $reviews = SeoArticleReview::withClosedCycles()->where('article_id', $articleId)->orderBy('id')->get();
        $reopened = SeoArticleReleaseEvent::query()->where('article_id', $articleId)->where('type', SeoArticleReleaseEvent::REOPENED)->orderBy('id')->get();
        $written = $releases->where('kind', SeoArticleRelease::AI_WRITE)->values();

        return $written->map(function (SeoArticleRelease $ai, int $i) use ($releases, $reviews, $reopened, $written): array {
            $next = $written[$i + 1] ?? null;
            $before = $releases->where('number', '<', $ai->number)->last();
            $versions = $releases->filter(static fn (SeoArticleRelease $r): bool => $r->number >= $ai->number && ($next === null || $r->number < $next->number))->values();
            $in = static fn (mixed $at): bool => $at !== null && $at->gte($ai->created_at) && ($next === null || $at->lt($next->created_at));
            // The release says which round a decision is about; without one, the time does.
            $decisions = $reviews->filter(static fn (SeoArticleReview $r): bool => $r->release_id !== null ? $versions->contains('id', $r->release_id) : $in($r->created_at))->values();
            $approval = $decisions->where('action_type', 'approve')->last();
            $approved = $approval?->release_id !== null ? $versions->firstWhere('id', $approval->release_id) : null;
            $brief = (array) ($ai->provenance['brief'] ?? []);
            $raw = json_decode((string) $ai->raw_output, true) ?: [];

            return [
                'article_id' => (int) $ai->article_id, 'site_id' => $ai->site_id, 'project_id' => $ai->project_id, 'task_id' => $ai->task_id,
                'work' => $brief['work'] ?? null, 'brief' => $brief,
                'ai' => ['release_id' => (int) $ai->id, 'number' => $ai->number, 'at' => $ai->created_at?->toIso8601String()]
                    + array_intersect_key((array) $ai->provenance, array_flip(['channel', 'provider', 'model', 'prompt_sha256', 'request_id', 'run_id']))
                    + ['prompt_kept' => isset($raw['prompt']) || collect($raw)->contains(static fn (mixed $s): bool => is_array($s) && isset($s['prompt']))],
                'replaced_release_id' => $before?->id,
                'versions' => $versions->map(static fn (SeoArticleRelease $r): array => [
                    'release_id' => (int) $r->id, 'number' => $r->number, 'kind' => $r->kind, 'actor_type' => $r->actor_type, 'actor_id' => $r->actor_id, 'at' => $r->created_at?->toIso8601String(),
                ])->all(),
                'decisions' => $this->decisions($decisions, $reopened->filter(static fn (SeoArticleReleaseEvent $e): bool => $versions->contains('id', $e->release_id))),
                'approved_release_id' => $approved?->id,
                'changes' => $this->compare($ai, $approved ?? $versions->last()),
                'missing' => array_values(array_filter([
                    ...array_map(static fn (string $g): string => 'ai_'.$g, (array) $ai->gaps),
                    $brief === [] ? 'brief' : null,
                    $versions->contains('kind', SeoArticleRelease::UNTRACKED) ? 'untracked_change' : null,
                    $approval !== null && $approved === null ? 'approved_version' : null,
                ])),
            ];
        })->all();
    }

    /**
     * @param  Collection<int, SeoArticleReview>  $reviews
     * @param  Collection<int, SeoArticleReleaseEvent>  $reopened
     * @return list<array<string, mixed>>
     */
    private function decisions(Collection $reviews, Collection $reopened): array
    {
        return $reviews->toBase()->map(static fn (SeoArticleReview $r): array => [
            'action' => $r->action_type, 'actor_id' => (int) $r->reviewer_id, 'actor_role' => $r->reviewer_role, 'note' => $r->note,
            'release_id' => $r->release_id, 'at' => $r->created_at?->toIso8601String(),
        ])->concat($reopened->toBase()->map(static fn (SeoArticleReleaseEvent $e): array => [
            'action' => 'reopen', 'actor_id' => (int) ($e->detail['actor_id'] ?? 0), 'actor_role' => null, 'note' => $e->detail['note'] ?? null,
            'release_id' => $e->release_id, 'at' => $e->created_at?->toIso8601String(),
        ]))->sortBy('at')->values()->all();
    }

    /**
     * What changed from one version to another, in blocks of text as a reader sees them.
     *
     * @return array<string, mixed>
     */
    public function compare(SeoArticleRelease $from, SeoArticleRelease $to): array
    {
        $a = self::blocks((string) $from->body);
        $b = self::blocks((string) $to->body);
        $count = static fn (array $blocks): int => array_sum(array_map(static fn (string $t): int => count(preg_split('/\s+/u', $t, -1, PREG_SPLIT_NO_EMPTY) ?: []), $blocks));
        $images = static fn (SeoArticleRelease $r): array => array_map(static fn (array $i): string => $i['role'].' '.$i['key'], (array) ($r->snapshot['images'] ?? []));
        $fields = array_values(array_filter(self::FIELDS, static fn (string $k): bool => ($from->snapshot[$k] ?? null) != ($to->snapshot[$k] ?? null)));

        return [
            'from_release_id' => (int) $from->id, 'to_release_id' => (int) $to->id,
            'same' => $from->id === $to->id || ArticleReleaseRecorder::sameContent($from, $to),
            'words' => [$count($a), $count($b)],
            'blocks_kept' => count($a) - count(self::without($a, $b)),
            'removed' => self::without($a, $b), 'added' => self::without($b, $a),
            'fields' => [...($from->title !== $to->title ? ['title'] : []), ...$fields, ...(ArticleReleaseSnapshot::attributes((array) $from->snapshot) !== ArticleReleaseSnapshot::attributes((array) $to->snapshot) ? ['attributes'] : []), ...($images($from) !== $images($to) ? ['images'] : [])],
        ];
    }

    /**
     * What the first list has more often than the second.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return list<string>
     */
    private static function without(array $a, array $b): array
    {
        $left = array_count_values($b);

        return array_values(array_filter($a, static function (string $t) use (&$left): bool {
            if (($left[$t] ?? 0) > 0) {
                $left[$t]--;

                return false;
            }

            return true;
        }));
    }

    /** @return list<string> */
    private static function blocks(string $html): array
    {
        $text = (string) preg_replace('/<\/?(?:p|h[1-6]|li|ul|ol|td|th|tr|table|blockquote|figure|figcaption|div|section|br|hr)\b[^>]*>/iu', "\n", $html);
        $lines = array_map(static fn (string $l): string => trim((string) preg_replace('/\s+/u', ' ', $l)), explode("\n", html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return array_values(array_filter($lines, static fn (string $l): bool => $l !== ''));
    }
}
