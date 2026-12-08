<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\PlanV2;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Omnichannel\Addons\AiPrompt\Support\AiCostPolicy;
use Omnichannel\Addons\AiPrompt\Support\AiCostPolicyScope;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleEditorSeoMetaService;
use Omnichannel\Addons\Content\Services\ArticleFaqGeneratorService;
use Omnichannel\Addons\Content\Services\ArticleFeaturedSnippetGeneratorService;
use Omnichannel\Addons\Content\Services\CtaAutomation\CtaAutomationService;
use Omnichannel\Addons\ContentProjects\Jobs\RunQuickFixItemJob;
use Throwable;

/**
 * Native Manager V0.4 (Plan V2, WP9) — Quick Fix as a controlled batch over existing single-article services.
 *
 * - The Manager selects articles and operations and starts the batch explicitly; nothing runs on approval alone.
 * - One queued job processes one item, then dispatches the next (concurrency 1 per run; per-article write lock).
 * - FAQ and Featured Snippet generation run inside AiCostPolicyScope FreeOnly: no paid model, no paid fallback; an
 *   unavailable free route fails the item (reported), it never escalates. CTA uses CtaAutomationService, which is
 *   free-only by design. Meta writes only the values the Manager approved in the plan — no AI, never the slug (O8).
 * - Local article only: no WordPress delivery, nothing is published, deleted or unpublished.
 * - Idempotent: (run, article, operation) is unique; an active_key prevents two runs fixing the same article +
 *   operation at once; FS / CTA / FAQ skip articles that already carry them (noop) instead of overwriting.
 */
final class QuickFixBatchService
{
    public const OPERATIONS = ['faq', 'featured_snippet', 'cta', 'meta'];

    public const MAX_ITEMS = 100;

    private const C = 'omi_seo_ai';

    public static function ready(): bool
    {
        return Schema::connection(self::C)->hasTable('seo_quick_fix_runs') && Schema::connection(self::C)->hasTable('seo_quick_fix_items');
    }

    /**
     * @param  array<string, mixed>  $input  {plan_ref, group_key, items: [{ref, fixes: [...], meta?: {meta_description?, focus_keyword?}}]}
     * @return array{status: int, body: array<string, mixed>}
     */
    public function start(int $siteId, array $input, int $actorId): array
    {
        if (! self::ready()) {
            return $this->error(503, 'quick_fix_unavailable', 'Quick Fix storage is not installed.');
        }
        $items = array_values(array_filter((array) ($input['items'] ?? []), 'is_array'));
        $planned = [];
        $rejected = [];
        foreach ($items as $item) {
            $ref = (string) ($item['ref'] ?? '');
            if (preg_match('/^article:([1-9]\d*)$/', $ref, $m) !== 1) {
                $rejected[] = ['ref' => $ref, 'reason' => 'invalid_ref'];

                continue;
            }
            foreach (array_values(array_unique(array_intersect((array) ($item['fixes'] ?? []), self::OPERATIONS))) as $op) {
                $planned[(int) $m[1].':'.$op] = ['article_id' => (int) $m[1], 'operation' => $op, 'meta' => is_array($item['meta'] ?? null) ? $item['meta'] : null];
            }
        }
        if ($planned === []) {
            return $this->error(422, 'nothing_to_fix', 'Select at least one article and one Quick Fix operation.');
        }
        if (count($planned) > self::MAX_ITEMS) {
            return $this->error(422, 'too_many_items', 'At most '.self::MAX_ITEMS.' article operations per batch.');
        }
        // B-70: per article, metadata runs first — Featured Snippet / FAQ / CTA read the focus keyword it may set.
        $order = array_flip(['meta', 'featured_snippet', 'faq', 'cta']);
        uasort($planned, static fn (array $a, array $b): int => [$a['article_id'], $order[$a['operation']]] <=> [$b['article_id'], $order[$b['operation']]]);
        $articleIds = array_values(array_unique(array_column($planned, 'article_id')));
        $inSite = array_fill_keys(DB::connection(self::C)->table('articles')->where('site_id', $siteId)->whereIn('id', $articleIds)
            ->whereNull('deleted_at')->pluck('id')->map(static fn ($v): int => (int) $v)->all(), true);

        $db = DB::connection(self::C);
        $runRef = 'qf_'.Str::lower((string) Str::ulid());
        $runId = $db->table('seo_quick_fix_runs')->insertGetId([
            'run_ref' => $runRef, 'site_id' => $siteId,
            'plan_ref' => isset($input['plan_ref']) ? mb_substr((string) $input['plan_ref'], 0, 80) : null,
            'group_key' => isset($input['group_key']) ? mb_substr((string) $input['group_key'], 0, 120) : null,
            'status' => 'queued', 'operations' => json_encode(array_values(array_unique(array_column($planned, 'operation')))),
            'total' => 0, 'created_by' => $actorId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $queued = 0;
        foreach ($planned as $p) {
            $state = 'queued';
            $error = null;
            if (! isset($inSite[$p['article_id']])) {
                [$state, $error] = ['blocked', 'article_not_in_website'];
            } elseif ($p['operation'] === 'meta' && trim((string) ($p['meta']['meta_description'] ?? '')) === '' && trim((string) ($p['meta']['focus_keyword'] ?? '')) === '') {
                [$state, $error] = ['blocked', 'meta_values_required'];
            }
            $row = [
                'run_id' => $runId, 'site_id' => $siteId, 'article_id' => $p['article_id'], 'operation' => $p['operation'],
                'state' => $state, 'error_code' => $error, 'input' => $p['meta'] !== null ? json_encode($p['meta'], JSON_UNESCAPED_UNICODE) : null,
                'active_key' => $state === 'queued' ? $siteId.':'.$p['article_id'].':'.$p['operation'] : null,
                'created_at' => now(), 'updated_at' => now(), 'finished_at' => $state === 'blocked' ? now() : null,
            ];
            try {
                $db->table('seo_quick_fix_items')->insert($row);
            } catch (QueryException) {
                // Same article + operation already queued/running in another batch: duplicate protection.
                $row['state'] = 'blocked';
                $row['error_code'] = 'already_running_elsewhere';
                $row['active_key'] = null;
                $row['finished_at'] = now();
                $db->table('seo_quick_fix_items')->insert($row);
            }
            $queued += $row['state'] === 'queued' ? 1 : 0;
        }
        $db->table('seo_quick_fix_runs')->where('id', $runId)->update(['total' => count($planned), 'status' => $queued > 0 ? 'queued' : 'completed_with_errors',
            'finished_at' => $queued > 0 ? null : now(), 'updated_at' => now()]);
        if ($queued > 0) {
            RunQuickFixItemJob::dispatch($runRef);
        }

        return ['status' => 202, 'body' => $this->present($runRef) + ['rejected' => $rejected]];
    }

    /** Process the next queued item of a run (called by the job). Returns true when more items remain. */
    public function processNext(string $runRef): bool
    {
        $db = DB::connection(self::C);
        $run = $db->table('seo_quick_fix_runs')->where('run_ref', $runRef)->first();
        if ($run === null || in_array($run->status, ['cancelled', 'completed', 'completed_with_errors'], true)) {
            return false;
        }
        $item = $db->transaction(function () use ($db, $run) {
            $next = $db->table('seo_quick_fix_items')->where('run_id', $run->id)->where('state', 'queued')->orderBy('id')->lockForUpdate()->first();
            if ($next !== null) {
                $db->table('seo_quick_fix_items')->where('id', $next->id)->update(['state' => 'running', 'started_at' => now(), 'attempts' => (int) $next->attempts + 1, 'updated_at' => now()]);
            }

            return $next;
        });
        if ($run->status === 'queued') {
            $db->table('seo_quick_fix_runs')->where('id', $run->id)->update(['status' => 'running', 'started_at' => now(), 'updated_at' => now()]);
        }
        if ($item === null) {
            $this->finish((int) $run->id);

            return false;
        }

        $user = User::query()->find((int) $run->created_by);
        if ($user instanceof User) {
            Auth::setUser($user); // queued writes need the approving Manager as the acting user (audit / ownership)
        }
        try {
            [$state, $result, $code, $message] = $this->runOperation((int) $item->article_id, (string) $item->operation, json_decode((string) $item->input, true) ?: []);
        } catch (Throwable $e) {
            report($e);
            [$state, $result, $code, $message] = ['failed', null, 'exception', mb_substr($e->getMessage(), 0, 1000)];
        }
        $db->table('seo_quick_fix_items')->where('id', $item->id)->update([
            'state' => $state, 'result' => $result !== null ? json_encode($result, JSON_UNESCAPED_UNICODE) : null,
            'error_code' => $code, 'error_message' => $message, 'active_key' => null, 'finished_at' => now(), 'updated_at' => now(),
        ]);
        $more = $db->table('seo_quick_fix_items')->where('run_id', $run->id)->where('state', 'queued')->exists();
        if (! $more) {
            $this->finish((int) $run->id);
        }

        return $more;
    }

    /** @return array{0: string, 1: array<string, mixed>|null, 2: string|null, 3: string|null} */
    private function runOperation(int $articleId, string $op, array $input): array
    {
        $lock = Cache::lock('article-write:'.$articleId, 300);
        if (! $lock->get()) {
            return ['failed', null, 'article_busy', 'Bài đang được ghi bởi tác vụ khác; thử lại sau.'];
        }
        try {
            $article = SeoArticle::query()->find($articleId);
            if (! $article instanceof SeoArticle) {
                return ['failed', null, 'article_not_found', null];
            }
            $body = (string) ($article->body ?? '');

            return match ($op) {
                'featured_snippet' => $this->featuredSnippet($article, $body),
                'faq' => $this->faq($article),
                'cta' => $this->cta($article),
                'meta' => $this->meta($article, $input),
                default => ['failed', null, 'unknown_operation', null],
            };
        } finally {
            $lock->release();
        }
    }

    private function featuredSnippet(SeoArticle $article, string $body): array
    {
        if (str_contains($body, \Omnichannel\Addons\Content\Support\FeaturedSnippetBodyPlacement::MARKER)) {
            return ['noop', ['reason' => 'already_has_featured_snippet'], null, null];
        }
        $html = AiCostPolicyScope::run(AiCostPolicy::FreeOnly, fn (): string => app(ArticleFeaturedSnippetGeneratorService::class)->generate($article));
        $integration = app(\Omnichannel\Addons\Content\Services\SpecializedWorkflow\ArticleFeaturedSnippetWorkflowIntegration::class);
        $r = $integration->applySnippetHtml($article, $html);

        return [($r['status'] ?? '') === 'applied' ? 'succeeded' : 'noop', $r, null, null];
    }

    private function faq(SeoArticle $article): array
    {
        $existing = DB::connection(self::C)->table('seo_faqs')->where('article_id', (int) $article->id)->count();
        if ($existing > 0) {
            return ['noop', ['reason' => 'already_has_faq', 'faq_count' => $existing], null, null];
        }
        $r = AiCostPolicyScope::run(AiCostPolicy::FreeOnly, fn (): array => app(ArticleFaqGeneratorService::class)->generate($article));

        return [((int) ($r['faq_count'] ?? 0)) > 0 ? 'succeeded' : 'failed', ['faq_count' => (int) ($r['faq_count'] ?? 0)], ((int) ($r['faq_count'] ?? 0)) > 0 ? null : 'no_faq_generated', null];
    }

    private function cta(SeoArticle $article): array
    {
        $r = app(CtaAutomationService::class)->attachGenerated($article);
        $status = (string) ($r['status'] ?? '');

        return match (true) {
            in_array($status, ['already_applied', 'empty'], true) => ['noop', $r, null, null],
            in_array($status, ['applied', 'ready'], true) => ['succeeded', $r, null, null],
            default => ['failed', $r, $status !== '' ? mb_substr($status, 0, 80) : 'cta_failed', isset($r['message']) ? mb_substr((string) $r['message'], 0, 1000) : null],
        };
    }

    private function meta(SeoArticle $article, array $input): array
    {
        $article->loadMissing('articleMetas');
        // B-71: the editor stores the canonical values in seo_focus_keyword / seo_meta_description (legacy keys as fallback).
        $metaValue = static fn (string ...$keys): string => (string) (collect($keys)->map(fn (string $k) => trim((string) ($article->articleMetas->firstWhere('meta_key', $k)->meta_value ?? '')))->first(fn (string $v) => $v !== '') ?? '');
        $currentFocus = $metaValue('seo_focus_keyword', 'focus_keyword');
        $currentDesc = $metaValue('seo_meta_description', 'meta_description');
        $focus = trim((string) ($input['focus_keyword'] ?? '')) !== '' ? trim((string) $input['focus_keyword']) : $currentFocus;
        $desc = trim((string) ($input['meta_description'] ?? '')) !== '' ? trim((string) $input['meta_description']) : $currentDesc;
        if ($focus === $currentFocus && $desc === $currentDesc) {
            return ['noop', ['reason' => 'values_unchanged'], null, null];
        }
        // Slug is never passed: Quick Fix does not change URLs (O8).
        app(ArticleEditorSeoMetaService::class)->persist($article, $focus, $desc, '');

        return ['succeeded', ['focus_keyword' => $focus !== $currentFocus, 'meta_description' => $desc !== $currentDesc, 'previous' => ['focus_keyword' => $currentFocus, 'meta_description' => $currentDesc]], null, null];
    }

    /** @param list<int> $siteIds @return array{status: int, body: array<string, mixed>} */
    public function status(array $siteIds, string $runRef): array
    {
        $run = $this->scopedRun($siteIds, $runRef);

        return $run === null ? $this->error(404, 'run_not_found', 'Quick Fix batch not found in your websites.') : ['status' => 200, 'body' => $this->present($runRef)];
    }

    /** Re-queue failed items (not blocked / noop / succeeded). @param list<int> $siteIds */
    public function retry(array $siteIds, string $runRef, int $actorId): array
    {
        $run = $this->scopedRun($siteIds, $runRef);
        if ($run === null) {
            return $this->error(404, 'run_not_found', 'Quick Fix batch not found in your websites.');
        }
        $db = DB::connection(self::C);
        $requeued = 0;
        foreach ($db->table('seo_quick_fix_items')->where('run_id', $run->id)->where('state', 'failed')->get() as $item) {
            try {
                $db->table('seo_quick_fix_items')->where('id', $item->id)->update(['state' => 'queued', 'error_code' => null, 'error_message' => null, 'finished_at' => null,
                    'active_key' => $item->site_id.':'.$item->article_id.':'.$item->operation, 'updated_at' => now()]);
                $requeued++;
            } catch (QueryException) {
                // already running elsewhere — stays failed
            }
        }
        if ($requeued > 0) {
            $db->table('seo_quick_fix_runs')->where('id', $run->id)->update(['status' => 'queued', 'finished_at' => null, 'updated_at' => now()]);
            RunQuickFixItemJob::dispatch($runRef);
        }

        return ['status' => 200, 'body' => $this->present($runRef) + ['requeued' => $requeued]];
    }

    /** @param list<int> $siteIds */
    public function cancel(array $siteIds, string $runRef): array
    {
        $run = $this->scopedRun($siteIds, $runRef);
        if ($run === null) {
            return $this->error(404, 'run_not_found', 'Quick Fix batch not found in your websites.');
        }
        $db = DB::connection(self::C);
        $db->table('seo_quick_fix_items')->where('run_id', $run->id)->where('state', 'queued')
            ->update(['state' => 'cancelled', 'active_key' => null, 'finished_at' => now(), 'updated_at' => now()]);
        $db->table('seo_quick_fix_runs')->where('id', $run->id)->whereNotIn('status', ['completed', 'completed_with_errors'])
            ->update(['status' => 'cancelled', 'finished_at' => now(), 'updated_at' => now()]);

        return ['status' => 200, 'body' => $this->present($runRef)];
    }

    private function finish(int $runId): void
    {
        $db = DB::connection(self::C);
        $bad = $db->table('seo_quick_fix_items')->where('run_id', $runId)->whereIn('state', ['failed', 'blocked'])->exists();
        $db->table('seo_quick_fix_runs')->where('id', $runId)->whereNotIn('status', ['cancelled'])
            ->update(['status' => $bad ? 'completed_with_errors' : 'completed', 'finished_at' => now(), 'updated_at' => now()]);
    }

    /** @param list<int> $siteIds */
    private function scopedRun(array $siteIds, string $runRef): ?object
    {
        if (! self::ready() || $runRef === '') {
            return null;
        }

        return DB::connection(self::C)->table('seo_quick_fix_runs')->where('run_ref', $runRef)->whereIn('site_id', $siteIds)->first();
    }

    /** @return array<string, mixed> */
    private function present(string $runRef): array
    {
        $db = DB::connection(self::C);
        $run = $db->table('seo_quick_fix_runs')->where('run_ref', $runRef)->first();
        $items = $db->table('seo_quick_fix_items')->where('run_id', $run->id)->orderBy('id')
            ->get(['article_id', 'operation', 'state', 'error_code', 'error_message', 'attempts', 'result', 'finished_at']);

        return [
            'run' => ['run_ref' => $run->run_ref, 'site_ref' => 'site:'.(int) $run->site_id, 'plan_ref' => $run->plan_ref, 'group_key' => $run->group_key,
                'status' => $run->status, 'total' => (int) $run->total, 'started_at' => $run->started_at, 'finished_at' => $run->finished_at],
            'counts' => $items->countBy('state')->all(),
            'items' => $items->map(static fn ($i): array => [
                'ref' => 'article:'.(int) $i->article_id, 'operation' => $i->operation, 'state' => $i->state, 'error_code' => $i->error_code,
                'error_message' => $i->error_message, 'attempts' => (int) $i->attempts, 'result' => $i->result ? json_decode((string) $i->result, true) : null,
                'finished_at' => $i->finished_at,
            ])->all(),
        ];
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function error(int $status, string $code, string $message): array
    {
        return ['status' => $status, 'body' => ['error' => ['code' => $code, 'message' => $message]]];
    }
}
