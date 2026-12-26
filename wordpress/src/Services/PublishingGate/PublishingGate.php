<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Services\PublishingGate;

use App\Models\Site;
use App\Models\User;
use Carbon\CarbonInterface;
use Closure;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Omnichannel\Addons\Content\Enums\ArticleReviewActionType;
use Omnichannel\Addons\Content\Exceptions\ArticleReviewException;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleReviewService;
use Omnichannel\Addons\Content\Services\Releases\ArticleReleaseState as State;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use Omnichannel\Addons\Seo\Services\SeoAnalyzerService;
use Omnichannel\Addons\WordPress\Services\PublishingGate\PublishingGateBlockedException as Blocked;
use Omnichannel\Addons\WordPress\Services\SideEffect\AutomationWordPressContext;
use Omnichannel\Addons\WordPress\Services\SideEffect\ManualWordPressContext;
use Omnichannel\Addons\WordPress\Services\SideEffect\WordPressExecutionContext;
use Omnichannel\Addons\WordPress\Services\SyncExclusion\WordPressSyncExclusionRegistry;
use Throwable;

/**
 * The one place that decides whether something may be written to WordPress (Mode 1: a person approves a version and
 * a person confirms sending that version).
 *
 * - off: nothing is checked. record: everything is checked and written down, nothing is refused.
 *   block: what does not pass is refused. A website in `block_sites` blocks whatever the mode is.
 * - An article is checked before anything is prepared or uploaded, and again right before each request.
 * - Not knowing means no: an error while checking refuses in block mode, and changes nothing in record mode.
 */
final class PublishingGate
{
    public const OFF = 'off';

    public const RECORD = 'record';

    public const BLOCK = 'block';

    private const C = 'omi_seo_ai';

    /** Channels in which a program, not a person, may have pressed the button. */
    private const MACHINE_CHANNELS = ['native_manager.', 'native_agent.', 'agent.', 'api.'];

    /** The delivery this process is busy with. */
    private ?PublishDelivery $delivery = null;

    private bool $readOnly = false;

    public function __construct(
        private readonly State $state,
        private readonly PublishConfirmations $confirmations,
        private readonly ApprovedArticleImages $images,
        private readonly WordPressSyncExclusionRegistry $exclusions,
    ) {}

    public static function mode(?int $siteId = null): string
    {
        if ($siteId !== null && in_array((string) $siteId, array_map('trim', explode(',', (string) config('seo-content-ai.publishing_gate.block_sites', ''))), true)) {
            return self::BLOCK;
        }
        $mode = strtolower(trim((string) config('seo-content-ai.publishing_gate.mode', self::RECORD)));

        return in_array($mode, [self::OFF, self::BLOCK], true) ? $mode : self::RECORD;
    }

    public static function blocks(?int $siteId): bool
    {
        return self::mode($siteId) === self::BLOCK;
    }

    public function delivery(): ?PublishDelivery
    {
        return $this->delivery;
    }

    /**
     * Sends an article. The check comes first, so a refused article leaves nothing on WordPress, images included.
     *
     * @param  Closure(): array<string, mixed>  $send
     * @return array<string, mixed>
     */
    public function deliver(SeoArticle $article, WordPressExecutionContext $context, string $operation, Closure $send): array
    {
        $mode = self::mode((int) $article->site_id);
        if ($mode === self::OFF || $this->delivery?->is($article, $context->correlationId())) {
            return $this->delivery === null ? $this->catching($send) : $send();
        }
        $outer = $this->delivery;
        $this->delivery = $mine = new PublishDelivery((int) $article->id, $context->correlationId(), $context);
        $sent = false;
        try {
            $this->article($article, $operation.':start', [], $mode);
            $result = $send();
            $sent = ($result['success'] ?? false) && ! ($result['skipped'] ?? false); // Skipped: nothing went out, the confirmation is still good.

            return $result;
        } catch (Blocked $e) {
            $this->endPlan($article, $e);

            return $e->toResult();
        } finally {
            $this->delivery = $outer;
            if ($mine->confirmationId !== null) {
                $this->quietly($mode, fn () => $this->confirmations->finish($mine->confirmationId, $mine->id, $sent));
            }
        }
    }

    /**
     * Right before a request that changes something on WordPress. Called by the gateway for every such request.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<int, string|null>  $attachments  existing images the request changes: id => address, when known
     *
     * @throws Blocked
     */
    public function assertWrite(string $operation, ?WordPressExecutionContext $context, ?int $siteId, ?SeoArticle $article, array $payload = [], array $attachments = []): void
    {
        if ($this->readOnly) {
            throw new Blocked(Blocked::DRY_RUN, ['operation' => $operation]);
        }
        $mode = self::mode($siteId);
        if ($mode === self::OFF) {
            return;
        }
        if (! str_starts_with($operation, 'article.') && ! str_starts_with($operation, 'media.')) {
            $this->decide($mode, $operation, null, $siteId, $article?->id, detail: ['kind' => 'not_article_content'], context: $context);

            return;
        }
        if ($attachments !== []) {
            $this->sharedImages($mode, $operation, $context, $siteId, $attachments, $this->delivery?->articleId);
        }
        $article ??= $this->delivery !== null ? SeoArticle::query()->find($this->delivery->articleId) : null;
        if ($article !== null) {
            $this->article($article, $operation, $payload, $mode, $context);

            return;
        }
        $person = $this->person();
        $this->decide($mode, $operation, $person === null ? Blocked::ACTOR : null, $siteId, null, detail: ['kind' => 'media_library', 'attachments' => array_keys($attachments)], context: $context);
    }

    /**
     * WordPress has the text. From here the delivery only finishes its own images, while SEO-OPS rewrites its copy of
     * the article, so the article is compared one last time now.
     *
     * @throws Blocked when the article changed while it was being sent
     */
    public function landed(SeoArticle $article): void
    {
        $delivery = $this->delivery;
        if ($delivery === null || $delivery->articleId !== (int) $article->id || $delivery->landed) {
            return;
        }
        $mode = self::mode((int) $article->site_id);
        if ($delivery->releaseId === null) {
            $delivery->landed = true; // Record mode let an unapproved article through: there is no version to compare with.

            return;
        }
        $state = $this->quietly($mode, fn () => $this->state->of($article));
        $same = $state !== null && $state['approval'] === State::VALID && $state['approved_release_id'] === $delivery->releaseId;
        $this->decide($mode, 'article.landed', $same ? null : Blocked::CHANGED_WHILE_SENDING, (int) $article->site_id, (int) $article->id, $state['approved_release_id'] ?? null);
        $delivery->landed = true;
    }

    /**
     * A person pressed a button that sends this article (or plans it). Writes down which version they mean.
     * Returns null when the sending may go on, or the refusal to show.
     *
     * @param  bool  $approve  the button said "approve and send": two records, one click
     * @return array<string, mixed>|null
     */
    public function click(SeoArticle $article, User $actor, string $via, bool $approve = false, ?CarbonInterface $scheduledAt = null): ?array
    {
        $mode = self::mode((int) $article->site_id);
        if ($mode === self::OFF) {
            return null;
        }
        try {
            if (! $this->mayConfirm($actor, $via)) {
                throw new Blocked(Blocked::ACTOR, ['via' => $via]);
            }
            $reason = $this->unfit($article, $state = $this->state->of($article));
            if ($approve && in_array($reason, [Blocked::NOT_APPROVED, Blocked::EXPIRED, Blocked::UNVERSIONED], true)) {
                try {
                    app(ArticleReviewService::class)->performAction($article, $actor, ArticleReviewActionType::Approve);
                } catch (ArticleReviewException) {
                    throw new Blocked($reason, ['via' => $via]); // Not theirs to approve, or not approvable: still not approved.
                }
                $reason = $this->unfit($article, $state = $this->state->of($article));
            }
            if ($reason !== null) {
                throw new Blocked($reason, ['via' => $via]);
            }
            $this->confirmations->add($article, (int) $state['approved_release_id'], (int) $actor->id, $via, $scheduledAt);
        } catch (Throwable $e) {
            $blocked = $e instanceof Blocked ? $e : new Blocked(Blocked::UNAVAILABLE);
            if ($blocked !== $e) {
                report($e);
            }

            return $mode === self::BLOCK ? $blocked->toResult() + ['status' => 'blocked', 'queued' => false, 'gate' => $blocked->reason] : null;
        }

        return null;
    }

    /**
     * What a screen needs to know before the button is pressed. Changes nothing and writes nothing down.
     *
     * @return array{mode: string, ready: bool, reason: ?string, message: ?string, can_approve_and_send: bool}
     */
    public function look(SeoArticle $article): array
    {
        $mode = self::mode((int) $article->site_id);
        try {
            $reason = $mode === self::OFF ? null : $this->unfit($article, $this->state->of($article));
        } catch (Throwable $e) {
            report($e);
            $reason = Blocked::UNAVAILABLE;
        }

        return [
            'mode' => $mode, 'ready' => $reason === null, 'reason' => $reason, 'message' => $reason !== null ? Blocked::MESSAGES[$reason] : null,
            'can_approve_and_send' => in_array($reason, [Blocked::NOT_APPROVED, Blocked::EXPIRED, Blocked::UNVERSIONED], true),
        ];
    }

    /** Why the scheduler may not start this article now, if so. In block mode a refused plan ends here instead of failing every minute. */
    public function plannedRefusal(SeoArticle $article): ?Blocked
    {
        if (! self::blocks((int) $article->site_id)) {
            return null;
        }
        $look = $this->look($article);
        $reason = $look['reason'] ?? ($this->confirmations->waiting((int) $article->id) ? null : Blocked::NOT_CONFIRMED);
        if ($reason === null) {
            return null;
        }
        $this->endPlan($article, $blocked = new Blocked($reason));

        return $blocked;
    }

    /** @param  list<int>  $articleIds */
    public function cancelConfirmations(array $articleIds, string $reason): void
    {
        if ($articleIds !== [] && self::mode() !== self::OFF) {
            $this->quietly(self::RECORD, fn () => $this->confirmations->cancel($articleIds, $reason));
        }
    }

    /**
     * Runs something that must not change anything on WordPress, whatever the mode is.
     *
     * @template T
     *
     * @param  Closure(): T  $do
     * @return T
     */
    public function withoutWriting(Closure $do): mixed
    {
        $before = $this->readOnly;
        $this->readOnly = true;
        try {
            return $do();
        } finally {
            $this->readOnly = $before;
        }
    }

    /**
     * The four questions, in order.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws Blocked
     */
    private function article(SeoArticle $article, string $operation, array $payload, string $mode, ?WordPressExecutionContext $context = null): void
    {
        $delivery = $this->delivery;
        $mine = $delivery !== null && $delivery->articleId === (int) $article->id;
        if ($mine && $delivery->landed && str_starts_with($operation, 'media.')) {
            $this->decide($mode, $operation, null, (int) $article->site_id, (int) $article->id, $delivery->releaseId, ['after_text' => true]);

            return;
        }
        $detail = [];
        $release = null;
        try {
            $reason = $this->unfit($article, $state = $this->state->of($article));
            $release = $state['approved_release_id'] ?? null;
            if ($reason === null && ! $mine) {
                $reason = Blocked::NOT_CONFIRMED; // A write that no delivery stands for.
            }
            if ($reason === null && $delivery->confirmationId === null) {
                $claim = $this->confirmations->claim((int) $article->id, (int) $release, $delivery->id);
                if (is_string($claim)) {
                    $reason = $claim;
                } else {
                    $delivery->confirmationId = (int) $claim->id;
                    $delivery->releaseId = (int) $release;
                }
            }
            if ($reason === null && $delivery->releaseId !== (int) $release) {
                $reason = Blocked::NOT_CONFIRMED; // Approved again, as another version, after the confirmation.
            }
            if ($reason === null && str_starts_with($operation, 'article.') && ($fields = $this->differs($article->fresh() ?? $article, $operation, $payload)) !== []) {
                $reason = Blocked::PAYLOAD_DIFFERS;
                $detail['fields'] = $fields;
            }
        } catch (Throwable $e) {
            report($e);
            $reason = Blocked::UNAVAILABLE;
            $detail['error'] = mb_substr($e->getMessage(), 0, 300);
        }
        $this->decide($mode, $operation, $reason, (int) $article->site_id, (int) $article->id, $release, $detail, $context);
    }

    /** @param  array<string, mixed>|null  $state */
    private function unfit(SeoArticle $article, ?array $state): ?string
    {
        $now = SeoArticle::query()->find((int) $article->id); // A deleted article is not found.
        if ($now === null) {
            return Blocked::ARCHIVED;
        }
        if ($state === null || in_array('state_unavailable', $state['evidence']['reasons'], true)) {
            return Blocked::UNAVAILABLE;
        }
        if ($state['archived']) {
            return Blocked::ARCHIVED;
        }
        if ($this->exclusions->isArticleExcluded($now)) {
            return Blocked::EXCLUDED;
        }

        return match ($state['approval']) {
            State::VALID => null,
            State::NONE => Blocked::NOT_APPROVED,
            State::EXPIRED => Blocked::EXPIRED,
            default => Blocked::UNVERSIONED,
        };
    }

    /**
     * What goes out next to the text can come from the screen instead of the article. The article itself was just
     * found equal to the approved version, so comparing with the article is comparing with that version.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function differs(SeoArticle $article, string $operation, array $payload): array
    {
        $text = static fn (mixed $v): string => trim(is_scalar($v) ? (string) $v : '');
        $title = $text($article->title);
        $focus = $text(app(SeoAnalyzerService::class)->resolveFocusKeywordForArticle($article));
        $meta = $article->articleMetas()->whereIn('meta_key', ['seo_meta_description', 'meta_description'])->pluck('meta_value')->map($text)->push('')->all();
        // SEO-OPS makes the address of a new post from the keyword: {@see WordPressArticleSyncService::resolveSlugForNewPost()}.
        $slugs = [$text($article->slug), ...($operation === 'article.create_post' ? array_map(Str::slug(...), [$focus, $text($article->slug), $title]) : [])];
        $known = array_filter($meta) !== [];
        $seo = is_array($payload['seo'] ?? null) ? $payload['seo'] : [];
        $fields = [];
        foreach ([
            'title' => [$payload, [$title]], 'slug' => [$payload, $slugs], 'seo_title' => [$seo, ['', $title]],
            'meta_description' => [$seo, $known ? array_filter($meta) : ['']], 'focus_keyword' => [$seo, [$focus]],
        ] as $field => [$from, $allowed]) {
            if (array_key_exists($field, $from) && ! in_array($text($from[$field]), $allowed, true)) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /** @param  array<int, string|null>  $attachments */
    private function sharedImages(string $mode, string $operation, ?WordPressExecutionContext $context, ?int $siteId, array $attachments, ?int $exceptArticleId): void
    {
        $reason = null;
        $detail = ['attachments' => array_keys($attachments)];
        try {
            $site = Site::query()->findOrFail((int) $siteId);
            if (($articles = $this->images->using($site, $attachments, $exceptArticleId)) !== []) {
                $reason = Blocked::IMAGE_IN_APPROVED_ARTICLE;
                $detail['articles'] = array_slice($articles, 0, 10);
            }
        } catch (Throwable $e) {
            report($e);
            $reason = Blocked::UNAVAILABLE;
        }
        if ($reason !== null) {
            $this->decide($mode, $operation, $reason, $siteId, null, detail: $detail, context: $context);
        }
    }

    /**
     * Writes the decision down and, in block mode, enforces it.
     *
     * @param  array<string, mixed>  $detail
     *
     * @throws Blocked
     */
    private function decide(string $mode, string $operation, ?string $reason, ?int $siteId, ?int $articleId, ?int $releaseId = null, array $detail = [], ?WordPressExecutionContext $context = null): void
    {
        $context ??= $this->delivery?->context;
        $row = [
            'operation' => mb_substr($operation, 0, 100),
            'path' => mb_substr(match (true) {
                $context instanceof ManualWordPressContext => 'manual:'.$context->reason,
                $context instanceof AutomationWordPressContext => 'automation:'.$context->automationExecutionId,
                default => $context?->origin() ?? 'direct',
            }, 0, 190),
            'user_id' => $context?->actorId() ?? Auth::id(), 'article_id' => $articleId, 'site_id' => $siteId ?: null, 'release_id' => $releaseId,
            'confirmation_id' => $this->delivery?->confirmationId, 'delivery' => $this->delivery?->id, 'mode' => $mode,
            'allowed' => $reason === null, 'reason' => $reason, 'detail' => $detail !== [] ? json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null,
            'created_at' => now(),
        ];
        // A nested transaction is a savepoint: failing to write this down does not spoil the work around it (PostgreSQL).
        $written = $this->quietly($mode, static fn (): bool => DB::connection(self::C)->transaction(static fn (): bool => DB::connection(self::C)->table('seo_publish_gate_decisions')->insert($row)));
        if ($mode !== self::BLOCK) {
            return;
        }
        if ($reason !== null) {
            throw new Blocked($reason, $detail);
        }
        if ($written !== true) {
            throw new Blocked(Blocked::UNAVAILABLE); // No write without a trace.
        }
    }

    /** Whoever planned the article hears that it did not go out, once. */
    private function endPlan(SeoArticle $article, Blocked $e): void
    {
        if ($e->reason === Blocked::ALREADY_SENDING) {
            return;
        }
        $this->quietly(self::BLOCK, function () use ($article, $e): void {
            $plan = $this->confirmations->endPlan((int) $article->id, $e->reason);
            $user = $plan !== null ? User::query()->find($plan->confirmed_by) : null;
            if ($user !== null) {
                Notification::make()->title('Bài hẹn giờ chưa được đăng')->body('"'.$article->title.'": '.$e->getMessage())->danger()->sendToDatabase($user);
            }
        });
    }

    /** Planner or Manager, in person. */
    private function mayConfirm(User $actor, string $via): bool
    {
        if (Str::startsWith($via, self::MACHINE_CHANNELS)) {
            return false;
        }

        return (int) Auth::id() === (int) $actor->id
            ? SeoAccessControl::canSyncArticlesToWordPress()
            : SeoAccessControl::roleForUser($actor) !== SeoAccessControl::ROLE_CONTENT_MANAGER;
    }

    private function person(): ?User
    {
        $user = Auth::user();
        $context = $this->delivery?->context;

        return $user instanceof User && ! $context instanceof AutomationWordPressContext && SeoAccessControl::canSyncArticlesToWordPress() ? $user : null;
    }

    private function catching(Closure $send): array
    {
        try {
            return $send();
        } catch (Blocked $e) {
            return $e->toResult();
        }
    }

    /** An error of the gate itself is reported; in block mode the caller then finds nothing and refuses. */
    private function quietly(string $mode, Closure $do): mixed
    {
        try {
            return $do();
        } catch (Throwable $e) {
            Log::error('publishing_gate.failed', ['mode' => $mode, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
