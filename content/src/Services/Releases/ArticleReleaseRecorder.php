<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\Releases;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoArticleEditorSession;
use Omnichannel\Addons\Content\Models\SeoArticleRelease;
use Omnichannel\Addons\Content\Models\SeoArticleReleaseEvent;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Throwable;

/**
 * Records the milestones of an article. It never stops the save it belongs to: what could not be recorded is kept as
 * a failure, and {@see ArticleReleaseState} then treats the article as one without evidence.
 *
 * It only writes its own two tables. It dispatches no event and starts no run, so no automation rule can react to it.
 */
final class ArticleReleaseRecorder
{
    private const C = 'omi_seo_ai';

    /** Longest text of a brief or prompt that is kept with a release. */
    private const MAX_TEXT = 200000;

    /** What an AI milestone must say about its origin. */
    private const REQUIRED = ['provider', 'model', 'prompt_sha256'];

    private const AI = [SeoArticleRelease::AI_WRITE, SeoArticleRelease::AI_AUDIT, SeoArticleRelease::AI_IMAGE];

    private static bool $ready = false;

    public function __construct(private readonly ArticleReleaseSnapshot $snapshots) {}

    public static function enabled(): bool
    {
        if (! filter_var(config('seo-content-ai.article_releases.record') ?? true, FILTER_VALIDATE_BOOL)) {
            return false;
        }

        return self::$ready = self::$ready || Schema::connection(self::C)->hasTable('seo_article_release_events');
    }

    /**
     * @param  array<string, mixed>  $provenance  channel, provider, model, prompt_sha256, request_id, …
     * @param  array<string, mixed>|null  $raw  what the AI answered, before SEO-OPS put the article together
     */
    public function record(SeoArticle|int $article, string $kind, ?int $actorId = null, array $provenance = [], ?array $raw = null): ?SeoArticleRelease
    {
        return $this->guarded($article, $kind, fn (SeoArticle $a): SeoArticleRelease => $this->store($a, $kind, $actorId, $provenance, $raw));
    }

    /**
     * Before something else changes, approves, sends or cleans the article: whatever it is now must be in a release.
     * Text saved in the editor belongs to the person who had it open; anything else is untracked.
     */
    public function ensureCurrent(SeoArticle|int $article, string $reason): ?SeoArticleRelease
    {
        return $this->guarded($article, 'before:'.$reason, function (SeoArticle $a) use ($reason): ?SeoArticleRelease {
            $last = self::latest((int) $a->id);
            if (trim((string) $a->body) === '' && ! self::held($a, $last)) {
                return $last; // Not written yet: nothing here to keep.
            }
            if ($last !== null && $this->unchanged($a, $last)) {
                return $last;
            }
            $editor = $last === null ? null : SeoArticleEditorSession::query()->where('article_id', (int) $a->id)
                ->where('heartbeat_at', '>=', $last->created_at)->orderByDesc('heartbeat_at')->value('user_id');

            return $this->store($a, $editor !== null ? SeoArticleRelease::STAFF_EDIT : SeoArticleRelease::UNTRACKED, $editor !== null ? (int) $editor : null, array_filter(['channel' => 'before:'.$reason, 'actor_from' => $editor !== null ? 'editor_session' : null]), null);
        });
    }

    /** The article reached WordPress. A sync rewrites image addresses and may change the slug, so its own result is kept too. */
    public function synced(SeoArticle|int $article, ?int $releaseId, string $sentBody, bool $complete = true): void
    {
        $this->guarded($article, 'synced', function (SeoArticle $a) use ($releaseId, $sentBody, $complete): ?SeoArticleRelease {
            $release = $releaseId !== null ? SeoArticleRelease::query()->find($releaseId) : null;
            $now = $this->snapshots->of($a, $sentBody, $release);
            SeoArticleReleaseEvent::query()->create([
                'article_id' => (int) $a->id, 'release_id' => $release?->id, 'type' => SeoArticleReleaseEvent::SYNCED,
                'body_hash' => $now['body_hash'], 'rest_hash' => $now['rest_hash'],
                'detail' => ['meaning_hash' => ArticleReleaseSnapshot::meaning($now['body'], $now['snapshot']['images']), 'rest_meaning' => ArticleReleaseSnapshot::restMeaning($now['title'], $now['snapshot'])] + ($complete ? [] : ['complete' => false]),
            ]);

            return $release;
        });
    }

    /** A decision that leaves no review row of its own. It belongs to the release the article is at. */
    public function reopened(SeoArticle|int $article, int $actorId, string $from, ?string $note): void
    {
        $this->guarded($article, 'reopened', function (SeoArticle $a) use ($actorId, $from, $note): ?SeoArticleRelease {
            $release = self::latest((int) $a->id);
            SeoArticleReleaseEvent::query()->create([
                'article_id' => (int) $a->id, 'release_id' => $release?->id, 'type' => SeoArticleReleaseEvent::REOPENED,
                'detail' => array_filter(['actor_id' => $actorId, 'from_status' => $from, 'note' => $note]),
            ]);

            return $release;
        });
    }

    /**
     * What was asked of the AI. The task can be edited, handed over or cleaned up later, so its words go with the text
     * they led to.
     *
     * @return array<string, string>
     */
    private static function brief(?SeoProjectTask $task): array
    {
        if ($task === null) {
            return [];
        }
        $text = [
            'work' => $task->type, 'content_type' => $task->post_type, 'keyword' => $task->keyword, 'title' => $task->title,
            'idea' => $task->source_content, 'brief' => $task->secondary_description, 'rewrite_reason' => $task->rewrite_notes,
            'gallery_description' => $task->description, 'product_type' => $task->loai_san_pham,
            'month' => substr((string) ($task->getRawOriginal('planning_month') ?? ''), 0, 7), 'source_key' => $task->source_key,
        ];

        return array_filter(array_map(static fn (mixed $v): string => mb_substr(trim((string) $v), 0, self::MAX_TEXT), $text), static fn (string $v): bool => $v !== '');
    }

    /** The prompt as an Agent sent it; no text, or one far too long, is left out rather than cut. */
    public static function promptText(mixed $prompt): ?string
    {
        return is_string($prompt) && trim($prompt) !== '' && mb_strlen($prompt) <= self::MAX_TEXT ? $prompt : null;
    }

    /**
     * What an Agent says about itself: which provider and model answered, and the hash of the text that was really sent.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function origin(array $input): array
    {
        $text = static fn (mixed $v, int $max): ?string => is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, $max) : null;
        $sha = static fn (mixed $v): ?string => is_string($v) && preg_match('/^[a-f0-9]{64}$/', $v) === 1 ? $v : null;
        $steps = [];
        foreach (array_slice(is_array($input['steps'] ?? null) ? $input['steps'] : [], 0, 20) as $s) {
            if (is_array($s) && ($name = $text($s['step'] ?? null, 40)) !== null) {
                $steps[] = array_filter(['step' => $name, 'model' => $text($s['model'] ?? null, 120), 'prompt_sha256' => $sha($s['prompt_sha256'] ?? null)]);
            }
        }

        return array_filter([
            'provider' => $text($input['provider'] ?? null, 80), 'model' => $text($input['model'] ?? null, 120),
            'prompt_sha256' => $sha($input['prompt_sha256'] ?? null), 'steps' => $steps ?: null,
            // Which confirmed business facts the writer was given, e.g. “hop-phat@3”.
            'business_facts' => preg_match('/^[a-z0-9-]{1,80}@\d{1,9}$/', (string) $text($input['business_facts'] ?? null, 100)) === 1 ? trim($input['business_facts']) : null,
        ]);
    }

    public static function latest(int $articleId): ?SeoArticleRelease
    {
        return SeoArticleRelease::query()->where('article_id', $articleId)->orderByDesc('number')->first();
    }

    /** Is the article still what its last release says, or what a sync made of it? */
    public function unchanged(SeoArticle $article, SeoArticleRelease $last): bool
    {
        $held = self::held($article, $last);
        if (! $held && trim((string) $article->body) === '' && $last->body !== '') {
            return false;
        }
        $now = $this->snapshots->of($article, $held ? (string) $last->body : null, $last);
        $sync = self::lastSync($last);

        // While WordPress holds the text, only the rest can still differ here.
        return self::same($last, $now) || ($sync !== null && ($held ? self::sameRest($sync, $now) : self::same($sync, $now)));
    }

    /** SEO-OPS empties the text of an article once WordPress has it. */
    private static function held(SeoArticle $article, ?SeoArticleRelease $last): bool
    {
        return $last !== null && trim((string) $article->body) === '' && self::lastSync($last) !== null;
    }

    private static function lastSync(SeoArticleRelease $release): ?SeoArticleReleaseEvent
    {
        return SeoArticleReleaseEvent::query()->where('release_id', $release->id)->where('type', SeoArticleReleaseEvent::SYNCED)->orderByDesc('id')->first();
    }

    /**
     * The same article for a reader, also when the editor wrote the same text as other HTML.
     *
     * @param  array{body: string, body_hash: string, rest_hash: string, snapshot: array<string, mixed>}  $snapshot
     */
    private static function same(SeoArticleRelease|SeoArticleReleaseEvent $kept, array $snapshot): bool
    {
        if (! self::sameRest($kept, $snapshot)) {
            return false;
        }
        if ($kept->body_hash === $snapshot['body_hash']) {
            return true;
        }
        $meaning = $kept instanceof SeoArticleRelease ? self::meaningOf($kept) : ($kept->detail['meaning_hash'] ?? null);

        return $meaning !== null && $meaning === ArticleReleaseSnapshot::meaning($snapshot['body'], $snapshot['snapshot']['images']);
    }

    /** @param  array{rest_hash: string, title: string, snapshot: array<string, mixed>}  $other */
    private static function sameRest(SeoArticleRelease|SeoArticleReleaseEvent $kept, array $other): bool
    {
        if ($kept->rest_hash === $other['rest_hash']) {
            return true;
        }
        $meaning = $kept instanceof SeoArticleRelease ? ArticleReleaseSnapshot::restMeaning((string) $kept->title, (array) $kept->snapshot) : ($kept->detail['rest_meaning'] ?? null);

        return $meaning !== null && $meaning === ArticleReleaseSnapshot::restMeaning($other['title'], $other['snapshot']);
    }

    /** Do two releases say the same to a reader? */
    public static function sameContent(SeoArticleRelease $a, SeoArticleRelease $b): bool
    {
        return self::sameRest($a, ['rest_hash' => $b->rest_hash, 'title' => (string) $b->title, 'snapshot' => (array) $b->snapshot]) && ($a->body_hash === $b->body_hash || (self::meaningOf($a) !== null && self::meaningOf($a) === self::meaningOf($b)));
    }

    private static function meaningOf(SeoArticleRelease $release): ?string
    {
        return (string) $release->body !== '' ? ArticleReleaseSnapshot::meaning((string) $release->body, $release->snapshot['images'] ?? []) : null;
    }

    private function store(SeoArticle $article, string $kind, ?int $actorId, array $provenance, ?array $raw): SeoArticleRelease
    {
        // Numbers follow each other per article: one writer at a time.
        SeoArticle::query()->whereKey((int) $article->id)->lockForUpdate()->value('id');
        $last = self::latest((int) $article->id);
        // Saving without a change is not a milestone.
        if ($last !== null && $this->unchanged($article, $last)) {
            return $last;
        }
        $now = $this->snapshots->of($article, self::held($article, $last) ? (string) $last->body : null, $last);
        $provenance = array_filter($provenance, static fn (mixed $v): bool => $v !== null && $v !== '');
        $gaps = in_array($kind, self::AI, true) ? array_values(array_filter(self::REQUIRED, static fn (string $k): bool => ! isset($provenance[$k]))) : [];
        if ($now['body'] === '') {
            $gaps[] = 'body'; // WordPress held the text before releases existed.
        }
        $task = SeoProjectTask::query()->where('article_id', (int) $article->id)->whereNull('archived_at')
            ->when(isset($provenance['task_id']), static fn ($q) => $q->orderByRaw('case when id = ? then 0 else 1 end', [(int) $provenance['task_id']]))
            ->orderByDesc('id')->first();
        if ($kind === SeoArticleRelease::AI_WRITE && ($brief = self::brief($task)) !== []) {
            $provenance['brief'] = $brief;
        }

        return SeoArticleRelease::query()->create([
            'article_id' => (int) $article->id, 'number' => (int) ($last?->number ?? 0) + 1, 'site_id' => (int) $article->site_id,
            'project_id' => $task?->project_id, 'task_id' => $task?->id, 'kind' => $kind,
            'actor_type' => match (true) {
                in_array($kind, self::AI, true) => 'ai',
                $kind === SeoArticleRelease::SYSTEM_EDIT => 'system',
                $kind === SeoArticleRelease::UNTRACKED => 'unknown',
                default => 'staff',
            },
            'actor_id' => $actorId, 'body_hash' => $now['body_hash'], 'rest_hash' => $now['rest_hash'], 'document_version' => (int) $article->document_version,
            'title' => mb_substr($now['title'], 0, 500), 'body' => $now['body'], 'snapshot' => $now['snapshot'],
            'provenance' => $provenance ?: null, 'gaps' => $gaps ?: null, 'raw_output' => $raw !== null ? json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) : null,
        ]);
    }

    /** @param  Closure(SeoArticle): ?SeoArticleRelease  $do */
    private function guarded(SeoArticle|int $article, string $what, Closure $do): ?SeoArticleRelease
    {
        $id = $article instanceof SeoArticle ? (int) $article->getKey() : $article;
        try {
            if ($id <= 0 || ! self::enabled()) {
                return null;
            }

            // A nested transaction is a savepoint: a failure here does not spoil the save around it (PostgreSQL).
            return DB::connection(self::C)->transaction(static fn (): ?SeoArticleRelease => $do(SeoArticle::query()->findOrFail($id)));
        } catch (Throwable $e) {
            Log::error('article_release.capture_failed', ['article_id' => $id, 'what' => $what, 'error' => $e->getMessage()]);
            try {
                DB::connection(self::C)->transaction(static fn () => SeoArticleReleaseEvent::query()->create([
                    'article_id' => $id, 'type' => SeoArticleReleaseEvent::CAPTURE_FAILED,
                    'detail' => ['what' => $what, 'error' => mb_substr($e->getMessage(), 0, 500)],
                ]));
            } catch (Throwable $again) {
                // The state still finds the gap: the article no longer matches its last release.
                Log::critical('article_release.failure_not_recorded', ['article_id' => $id, 'what' => $what, 'error' => $again->getMessage()]);
            }

            return null;
        }
    }
}
