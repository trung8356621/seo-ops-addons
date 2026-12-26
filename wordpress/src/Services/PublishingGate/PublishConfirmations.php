<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Services\PublishingGate;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\WordPress\Models\SeoArticlePublishConfirmation as Confirmation;

/**
 * Confirmations of "send this release". One confirmation is good for one delivery: the delivery claims it, gives it
 * back when it fails, and uses it up when it succeeds. That is also why two clicks at once send an article once.
 */
final class PublishConfirmations
{
    private const C = 'omi_seo_ai';

    /** A delivery that died without giving its confirmation back; longer than the longest sync job (10 minutes). */
    private const ABANDONED_MINUTES = 15;

    public function add(SeoArticle $article, int $releaseId, int $userId, string $via, ?CarbonInterface $scheduledAt = null): Confirmation
    {
        return DB::connection(self::C)->transaction(function () use ($article, $releaseId, $userId, $via, $scheduledAt): Confirmation {
            SeoArticle::query()->whereKey((int) $article->id)->lockForUpdate()->value('id');
            foreach (Confirmation::query()->open()->where('article_id', (int) $article->id)->get() as $open) {
                if ($open->delivery !== null && ! $this->abandoned($open)) {
                    if ((int) $open->release_id === $releaseId) {
                        return $open; // Being sent right now: a second click is the same wish.
                    }

                    continue;
                }
                if ((int) $open->release_id === $releaseId && (int) $open->confirmed_by === $userId && $open->scheduled_at?->timestamp === $scheduledAt?->timestamp) {
                    return $open; // The same person asked for exactly this already.
                }
                $open->forceFill(['cancelled_at' => now(), 'cancel_reason' => 'replaced'])->save();
            }

            return Confirmation::query()->create([
                'article_id' => (int) $article->id, 'site_id' => (int) $article->site_id ?: null, 'release_id' => $releaseId,
                'confirmed_by' => $userId, 'via' => mb_substr($via, 0, 120), 'post_status' => 'publish', 'scheduled_at' => $scheduledAt,
            ]);
        });
    }

    /** @return Confirmation|string the confirmation this delivery now holds, or why there is none */
    public function claim(int $articleId, int $releaseId, string $delivery): Confirmation|string
    {
        $open = Confirmation::query()->open()->where('article_id', $articleId)->where('release_id', $releaseId)->orderByDesc('id')->get();
        if ($open->isEmpty()) {
            return PublishingGateBlockedException::NOT_CONFIRMED;
        }
        $due = $open->first(static fn (Confirmation $c): bool => $c->scheduled_at === null || $c->scheduled_at->lte(now()));
        if ($due === null) {
            return PublishingGateBlockedException::NOT_DUE;
        }
        Confirmation::query()->open()->whereKey($due->id)
            ->where(static fn ($q) => $q->whereNull('delivery')->orWhere('claimed_at', '<', now()->subMinutes(self::ABANDONED_MINUTES)))
            ->update(['delivery' => $delivery, 'claimed_at' => now()]);
        $due->refresh();

        return $due->delivery === $delivery && $due->used_at === null && $due->cancelled_at === null ? $due : PublishingGateBlockedException::ALREADY_SENDING;
    }

    /** Success uses it up. After a failure the same version may be sent again without asking the person again. */
    public function finish(int $id, string $delivery, bool $sent): void
    {
        Confirmation::query()->open()->whereKey($id)->where('delivery', $delivery)
            ->update($sent ? ['used_at' => now()] : ['delivery' => null, 'claimed_at' => null]);
    }

    /** @param  list<int>  $articleIds */
    public function cancel(array $articleIds, string $reason): void
    {
        Confirmation::query()->open()->whereIn('article_id', $articleIds)->whereNull('delivery')
            ->update(['cancelled_at' => now(), 'cancel_reason' => mb_substr($reason, 0, 120)]);
    }

    /** Is there a confirmation that a delivery could use now? */
    public function waiting(int $articleId): bool
    {
        return Confirmation::query()->open()->where('article_id', $articleId)->where(static fn ($q) => $q->whereNull('scheduled_at')->orWhere('scheduled_at', '<=', now()))->exists();
    }

    /** The planned moment came and the gate refused: the plan is over. Returns whose plan it was. */
    public function endPlan(int $articleId, string $reason): ?Confirmation
    {
        $plan = Confirmation::query()->open()->where('article_id', $articleId)->whereNotNull('scheduled_at')->where('scheduled_at', '<=', now())->whereNull('delivery')->orderByDesc('id')->first();
        $ended = $plan !== null && Confirmation::query()->open()->whereKey($plan->id)->update(['cancelled_at' => now(), 'cancel_reason' => mb_substr($reason, 0, 120)]) === 1;

        return $ended ? $plan : null;
    }

    private function abandoned(Confirmation $c): bool
    {
        return $c->claimed_at === null || $c->claimed_at->lt(now()->subMinutes(self::ABANDONED_MINUTES));
    }
}
