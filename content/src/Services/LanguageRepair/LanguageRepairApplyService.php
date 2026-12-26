<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\LanguageRepair;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoArticleLanguageIssue;
use Omnichannel\Addons\Content\Models\SeoArticleLanguageRepairBatch;
use Omnichannel\Addons\Content\Services\ArticleEditor\ArticleEditorSessionException;
use Omnichannel\Addons\Content\Services\ArticleEditor\ArticleEditorSessionService;
use Omnichannel\Addons\Content\Services\ArticleEditorPersistService;
use Omnichannel\Addons\Content\Services\SeoArticleRevisionService;
use Omnichannel\Addons\Content\Support\ArticleEditorSaveContext;
use Omnichannel\Addons\Content\Support\ArticleWordPressPostType;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;

/**
 * BLR-C: apply persisted `repair_ready` outputs to articles and verify them.
 *
 * Text-node-only surgery on the stored HTML (tags, attributes, links, images, shortcodes,
 * FAQ and CTA markup are never re-serialized), full block/structure verification, then the
 * canonical editor writer under a row lock with body-hash + document_version checks.
 * Re-runnable: it never calls the model.
 */
final class LanguageRepairApplyService
{
    private const CONNECTION = 'omi_seo_ai';

    public function __construct(
        private readonly LanguageRepairBatchService $batches,
        private readonly ArticleLanguageIssueScanService $scanner,
        private readonly UnexpectedUnicodeScriptDetector $detector,
        private readonly ArticleEditorPersistService $persist,
        private readonly SeoArticleRevisionService $revisions,
        private readonly ArticleTextBlockIndex $index = new ArticleTextBlockIndex(),
    ) {}

    /** @return array{status: string, articles: array<int, array<string, mixed>>} */
    public function applyBatch(SeoArticleLanguageRepairBatch $batch): array
    {
        $results = [];
        $ready = $this->batches->issuesIn($batch, LanguageRepairStatus::ISSUE_REPAIR_READY);
        foreach ($ready->groupBy('article_id') as $articleId => $issues) {
            try {
                $results[(int) $articleId] = $this->applyArticle((int) $articleId, $issues->all(), $batch);
            } catch (\Throwable $exception) {
                Log::warning('language_repair.apply_failed', [
                    'batch_id' => (int) $batch->getKey(),
                    'article_id' => (int) $articleId,
                    'error' => $exception->getMessage(),
                ]);
                $results[(int) $articleId] = ['status' => 'error', 'message' => $exception->getMessage()];
            }
        }

        return ['status' => $this->settleBatch($batch), 'articles' => $results];
    }

    /**
     * @param  list<SeoArticleLanguageIssue>  $issues  repair_ready issues of one article
     * @return array<string, mixed>
     */
    public function applyArticle(int $articleId, array $issues, SeoArticleLanguageRepairBatch $batch): array
    {
        $article = SeoArticle::query()->find($articleId);
        $blocker = $this->batches->policyBlocker($article) ?? $this->applyBlocker($article);
        if ($blocker !== null) {
            return ['status' => 'deferred', 'reason' => $blocker];
        }

        $body = (string) $article->body;
        $blocks = $this->index->blocks($body);
        $html = $body;
        $targets = [];
        foreach ($issues as $issue) {
            $output = json_decode((string) $issue->repair_output, true);
            $repaired = is_array($output) ? (string) ($output['repaired_text'] ?? '') : '';
            $block = $this->batches->matchBlock($blocks, $issue);
            if ($repaired === '' || $block === null) {
                $this->closeIssue($issue, LanguageRepairStatus::ISSUE_STALE, ['stale_reason' => $repaired === '' ? 'repair_output_missing' : 'source_block_changed']);

                continue;
            }
            // Re-validate against the CURRENT block text (never the stored output alone).
            $check = (new LanguageRepairOutputValidator($this->detector))->validateOne([
                'issue_id' => (int) $issue->getKey(),
                'text' => $block['text'],
                'target_language' => (string) $issue->target_language,
                'protected_terms' => [(string) ($article->title ?? '')],
            ], ['repaired_text' => $repaired]);
            if (! $check['ok']) {
                $this->closeIssue($issue, LanguageRepairStatus::ISSUE_FAILED, ['apply_rejected_code' => $check['code']]);

                continue;
            }
            $patched = $this->patchBlock($html, $block, $check['edits']);
            if ($patched === null) {
                $this->closeIssue($issue, LanguageRepairStatus::ISSUE_FAILED, ['apply_rejected_code' => 'text_node_not_uniquely_addressable']);

                continue;
            }
            $html = $patched;
            $targets[$block['locator']] = ['issue' => $issue, 'expected' => $check['repaired_text']];
        }

        if ($targets === []) {
            return ['status' => 'nothing_applicable'];
        }
        if (! $this->structureIntact($body, $html, $blocks, array_map(static fn (array $t): string => $t['expected'], $targets))) {
            foreach ($targets as $target) {
                $this->closeIssue($target['issue'], LanguageRepairStatus::ISSUE_FAILED, ['apply_rejected_code' => 'structure_changed']);
            }

            return ['status' => 'rejected', 'reason' => 'structure_changed'];
        }

        $written = $this->persistBody($article, $body, $html, $batch);
        if ($written['status'] !== 'written') {
            return $written;
        }

        return $this->verify($written['article'], $targets, $batch);
    }

    /** Extra BLR-C guards on top of the BLR-B article policy. */
    private function applyBlocker(SeoArticle $article): ?string
    {
        $slug = (string) ($article->slug ?? '');
        if ($slug !== '' && \Illuminate\Support\Str::slug($slug) !== $slug) {
            return 'slug_not_canonical';
        }
        if (class_exists(SeoProjectTask::class)
            && SeoProjectTask::query()->where('article_id', (int) $article->getKey())->whereNotNull('scheduled_publish_at')->exists()) {
            return 'scheduled_publish';
        }
        try {
            app(ArticleEditorSessionService::class)->assertNoActiveEditorSession($article, 'language_repair_apply');
        } catch (ArticleEditorSessionException) {
            return 'active_editor_session';
        }

        return null;
    }

    /**
     * Replace the whole text node(s) touched by the edits, located by exact unique match in the
     * stored HTML. Returns null when any edit spans nodes or the node text is not unique.
     *
     * @param array{text_nodes: list<string>, text: string} $block
     * @param list<array{start: int, end: int, replacement: string}> $edits
     */
    private function patchBlock(string $html, array $block, array $edits): ?string
    {
        $map = $this->normalizedMap($block['text_nodes']);
        if ($map['text'] !== $block['text']) {
            return null;
        }
        $perNode = [];
        foreach ($edits as $edit) {
            $located = $this->locate($map['positions'], $edit['start'], $edit['end'], $block['text_nodes']);
            if ($located === null) {
                return null;
            }
            $perNode[$located['node']][] = $located + ['replacement' => $edit['replacement']];
        }

        foreach ($perNode as $node => $nodeEdits) {
            $original = $block['text_nodes'][$node];
            $updated = $original;
            usort($nodeEdits, static fn (array $a, array $b): int => $b['from'] <=> $a['from']);
            foreach ($nodeEdits as $edit) {
                $updated = mb_substr($updated, 0, $edit['from']).$edit['replacement'].mb_substr($updated, $edit['to']);
            }
            $replaced = $this->replaceUnique($html, $original, $updated);
            if ($replaced === null) {
                return null;
            }
            $html = $replaced;
        }

        return $html;
    }

    /**
     * @param list<string> $nodes
     * @return array{text: string, positions: list<array{node: int, from: int, to: int}>}
     */
    private function normalizedMap(array $nodes): array
    {
        $chars = [];
        foreach ($nodes as $nodeIndex => $text) {
            foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $offset => $character) {
                $chars[] = ['c' => $character, 'node' => $nodeIndex, 'offset' => $offset];
            }
        }
        $text = '';
        $positions = [];
        $count = count($chars);
        $i = 0;
        while ($i < $count && preg_match('/\s/u', $chars[$i]['c']) === 1) {
            $i++;
        }
        $last = $count - 1;
        while ($last >= $i && preg_match('/\s/u', $chars[$last]['c']) === 1) {
            $last--;
        }
        for (; $i <= $last; $i++) {
            if (preg_match('/\s/u', $chars[$i]['c']) === 1) {
                $j = $i;
                while ($j + 1 <= $last && preg_match('/\s/u', $chars[$j + 1]['c']) === 1) {
                    $j++;
                }
                $sameNode = $chars[$i]['node'] === $chars[$j]['node'];
                $positions[] = $sameNode
                    ? ['node' => $chars[$i]['node'], 'from' => $chars[$i]['offset'], 'to' => $chars[$j]['offset'] + 1]
                    : ['node' => -1, 'from' => 0, 'to' => 0];
                $text .= ' ';
                $i = $j;

                continue;
            }
            $positions[] = ['node' => $chars[$i]['node'], 'from' => $chars[$i]['offset'], 'to' => $chars[$i]['offset'] + 1];
            $text .= $chars[$i]['c'];
        }

        return ['text' => $text, 'positions' => $positions];
    }

    /**
     * @param list<array{node: int, from: int, to: int}> $positions
     * @param list<string> $nodes
     * @return array{node: int, from: int, to: int}|null
     */
    private function locate(array $positions, int $start, int $end, array $nodes): ?array
    {
        if ($end > $start) {
            $first = $positions[$start] ?? null;
            $lastPos = $positions[$end - 1] ?? null;
            if ($first === null || $lastPos === null || $first['node'] < 0 || $first['node'] !== $lastPos['node']) {
                return null;
            }
            for ($k = $start; $k < $end; $k++) {
                if ($positions[$k]['node'] !== $first['node']) {
                    return null;
                }
            }

            return ['node' => $first['node'], 'from' => $first['from'], 'to' => $lastPos['to']];
        }
        // Pure insertion: attach to the preceding character's node when possible.
        $before = $positions[$start - 1] ?? null;
        if ($before !== null && $before['node'] >= 0) {
            return ['node' => $before['node'], 'from' => $before['to'], 'to' => $before['to']];
        }
        $after = $positions[$start] ?? null;
        if ($after !== null && $after['node'] >= 0) {
            return ['node' => $after['node'], 'from' => $after['from'], 'to' => $after['from']];
        }

        return null;
    }

    private function replaceUnique(string $html, string $old, string $new): ?string
    {
        if (trim($old) === '') {
            return null;
        }
        $encoders = [
            static fn (string $s): string => $s,
            static fn (string $s): string => htmlspecialchars($s, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8', false),
            static fn (string $s): string => str_replace("\u{00A0}", '&nbsp;', htmlspecialchars($s, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8', false)),
        ];
        $hits = [];
        foreach ($encoders as $encode) {
            $needle = $encode($old);
            if (isset($hits[$needle])) {
                continue;
            }
            $hits[$needle] = [substr_count($html, $needle), $encode($new)];
        }
        $total = array_sum(array_map(static fn (array $hit): int => $hit[0], $hits));
        if ($total !== 1) {
            return null;
        }
        foreach ($hits as $needle => [$count, $replacement]) {
            if ($count === 1) {
                $position = strpos($html, (string) $needle);

                return substr_replace($html, $replacement, (int) $position, strlen((string) $needle));
            }
        }

        return null;
    }

    /**
     * Every block keeps its locator and text except the targets, which must equal the expected
     * repaired text; tag/shortcode/link/image counts are unchanged.
     *
     * @param list<array{locator: string, text: string}> $before
     * @param array<string, string> $expected locator => repaired text
     */
    private function structureIntact(string $oldHtml, string $newHtml, array $before, array $expected): bool
    {
        foreach (['<', '>', '[', ']', 'href=', 'src=', 'seo-managed-cta', '<img', '<a '] as $marker) {
            if (substr_count($oldHtml, $marker) !== substr_count($newHtml, $marker)) {
                return false;
            }
        }
        $after = $this->index->blocks($newHtml);
        if (count($after) !== count($before)) {
            return false;
        }
        foreach ($before as $i => $block) {
            if ($after[$i]['locator'] !== $block['locator']) {
                return false;
            }
            $want = $expected[$block['locator']] ?? $block['text'];
            if ($after[$i]['text'] !== $want) {
                return false;
            }
        }

        return true;
    }

    /** @return array{status: string, reason?: string, article?: SeoArticle} */
    private function persistBody(SeoArticle $article, string $expectedBody, string $html, SeoArticleLanguageRepairBatch $batch): array
    {
        $articleId = (int) $article->getKey();
        $expectedVersion = (int) ($article->document_version ?? 1);
        $context = null;

        $outcome = DB::connection(self::CONNECTION)->transaction(function () use ($articleId, $expectedBody, $expectedVersion, $html, $batch, &$context): array {
            $row = SeoArticle::query()->whereKey($articleId)->lockForUpdate()->first();
            if (! $row instanceof SeoArticle) {
                return ['status' => 'deferred', 'reason' => 'article_missing'];
            }
            if (! hash_equals(hash('sha256', $expectedBody), hash('sha256', (string) $row->body))
                || (int) ($row->document_version ?? 1) !== $expectedVersion) {
                return ['status' => 'deferred', 'reason' => 'concurrent_article_change'];
            }

            app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->ensureCurrent($row, 'language_repair');
            $owner = $row->user_id;
            $title = trim((string) ($row->title ?? ''));
            $this->revisions->ensureBaselineBeforeAiApply($row, $expectedBody, $title, [
                'language_repair_baseline' => true,
                'language_repair_batch_id' => (int) $batch->getKey(),
            ], null);

            $context = ArticleEditorSaveContext::fromBundle($row, [
                'article_meta' => ['title' => $title, 'slug' => (string) ($row->slug ?? '')],
                'publish_box' => [
                    'post_type' => ArticleWordPressPostType::resolve($row),
                    'status' => (string) ($row->status ?? 'draft'),
                ],
            ]);
            $this->persist->writeArticleRow($row, $context, $html);

            // System writer has no acting user: never let the editor writer reassign ownership.
            if ((string) (SeoArticle::query()->whereKey($articleId)->value('user_id') ?? '') !== (string) ($owner ?? '')) {
                SeoArticle::query()->whereKey($articleId)->toBase()->update(['user_id' => $owner]);
            }

            return ['status' => 'written'];
        });

        if ($outcome['status'] !== 'written') {
            return $outcome;
        }

        $fresh = SeoArticle::query()->findOrFail($articleId);
        // The body is committed; post-save side effects (images, revision, keyword links) must not
        // leave verified repairs stuck in repair_ready.
        try {
            $this->persist->runAfterPersistSideEffects($fresh, $context, (string) $fresh->body);
        } catch (\Throwable $exception) {
            Log::warning('language_repair.after_persist_side_effects_failed', [
                'article_id' => $articleId,
                'error' => $exception->getMessage(),
            ]);
        }

        app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->record($articleId, \Omnichannel\Addons\Content\Models\SeoArticleRelease::SYSTEM_EDIT, null, ['channel' => 'language_repair', 'batch_id' => (int) $batch->getKey()]);

        return ['status' => 'written', 'article' => SeoArticle::query()->findOrFail($articleId)];
    }

    /**
     * @param array<string, array{issue: SeoArticleLanguageIssue, expected: string}> $targets
     * @return array<string, mixed>
     */
    private function verify(SeoArticle $article, array $targets, SeoArticleLanguageRepairBatch $batch): array
    {
        $persisted = (string) $article->body;
        $blocks = $this->index->blocks($persisted);
        $verified = [];
        foreach ($targets as $locator => $target) {
            $block = $this->index->find($blocks, $locator);
            $ok = $block !== null
                && $block['text'] === $target['expected']
                && $this->detector->detect($block['text'], (string) $target['issue']->target_language, [], [(string) ($article->title ?? '')]) === [];
            $this->closeIssue(
                $target['issue'],
                $ok ? LanguageRepairStatus::ISSUE_REPAIRED : LanguageRepairStatus::ISSUE_FAILED,
                $ok
                    ? ['applied_locator' => $locator, 'applied_content_hash' => hash('sha256', $persisted)]
                    : ['apply_rejected_code' => 'verify_failed', 'applied_content_hash' => hash('sha256', $persisted)],
            );
            $verified[$locator] = $ok;
        }

        // Refresh BLR-A state for the final body (repaired rows are no longer `pending`).
        try {
            $this->scanner->rescanPersistedBody($article, ['source' => 'language_repair', 'language_repair_batch_id' => (int) $batch->getKey()]);
        } catch (\Throwable $exception) {
            Log::warning('language_repair.rescan_failed', ['article_id' => (int) $article->getKey(), 'error' => $exception->getMessage()]);
        }

        return [
            'status' => in_array(false, $verified, true) ? 'applied_with_failures' : 'applied',
            'verified' => $verified,
            'content_hash' => hash('sha256', $persisted),
        ];
    }

    /** @param array<string, mixed> $extra */
    private function closeIssue(SeoArticleLanguageIssue $issue, string $status, array $extra): void
    {
        $output = json_decode((string) $issue->repair_output, true);
        $output = is_array($output) ? $output : [];
        $issue->forceFill([
            'status' => $status,
            'resolved_at' => now(),
            'repair_output' => json_encode(array_merge($output, $extra, ['closed_at' => now()->toIso8601String()]), JSON_UNESCAPED_UNICODE),
            'lock_version' => (int) $issue->lock_version + 1,
        ])->save();
    }

    private function settleBatch(SeoArticleLanguageRepairBatch $batch): string
    {
        $counts = SeoArticleLanguageIssue::query()
            ->where('repair_batch_id', (int) $batch->getKey())
            ->selectRaw('status, COUNT(*) as n')
            ->groupBy('status')
            ->pluck('n', 'status')
            ->map(static fn ($n): int => (int) $n)
            ->all();
        $repaired = $counts[LanguageRepairStatus::ISSUE_REPAIRED] ?? 0;
        $waiting = ($counts[LanguageRepairStatus::ISSUE_REPAIR_READY] ?? 0) + ($counts[LanguageRepairStatus::ISSUE_CLAIMED] ?? 0);
        $total = array_sum($counts);

        if ($waiting > 0) {
            $batch->forceFill([
                'status' => LanguageRepairStatus::BATCH_OUTPUTS_READY,
                'failure_message' => $waiting.' issue(s) waiting for apply retry',
            ])->save();

            return LanguageRepairStatus::BATCH_OUTPUTS_READY;
        }
        $status = match (true) {
            $repaired > 0 && $repaired === $total => LanguageRepairStatus::BATCH_COMPLETED,
            $repaired > 0 => LanguageRepairStatus::BATCH_PARTIAL,
            default => LanguageRepairStatus::BATCH_FAILED,
        };
        $this->batches->finishBatch($batch, $status, $repaired === $total ? null : (json_encode($counts) ?: null));

        return $status;
    }
}
