<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\InternalLink\SemanticTag;

use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Support\ArticleLanguageCode;
use Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\Feedback\SemanticFeedbackRecorder;
use Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\Feedback\SemanticFeedbackSignal;
use Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\SemanticTagLabelKey;
use Omnichannel\Addons\Seo\Support\SeoSuggestionUrlNormalizer;
use Throwable;

/**
 * Semantic Behavioral Learning V1 — server gate for editor feedback. The client only aggregates behaviour; this
 * class validates, normalizes and scopes it (site + language from the article, contexts from server data).
 *
 * Batch events (states, not clicks):
 * - {type: "tag", tag_label, state: dismissed|custom|none}               → tag_context (article contexts + local)
 * - {type: "phrase", tag_label, phrase, state: pos|neg|none}            → tag_phrase (tag level + local)
 * - {type: "link_removed", anchor_text, href, document_version}         → anchor_target "removed" (weak), only
 *   when that version is saved and the link is really gone from the SAVED body.
 * Saved links are recorded by the confirm gate only (Save ACK path): recordConfirmedLink().
 * Negative feedback never creates Keywords or Semantic Tags (identities are normalized text).
 */
final class SemanticTagFeedbackGate
{
    private const CONNECTION = 'omi_seo_ai';

    private const TAG_STATES = ['dismissed', 'custom', 'none'];

    private const PHRASE_STATES = ['pos', 'neg', 'none'];

    public function __construct(
        private readonly SemanticFeedbackRecorder $recorder,
        private readonly SemanticFeedbackContext $context,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('semantic_tags.feedback_enabled', false) && SemanticFeedbackRecorder::available();
    }

    /**
     * @param  array<string, mixed>  $input  {batch_id, attempt?, events: list}
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function record(SeoArticle $article, array $input, ?int $userId): array
    {
        if (! self::enabled()) {
            return [200, ['status' => 'disabled']];
        }
        $siteId = (int) ($article->site_id ?? 0);
        $language = ArticleLanguageCode::normalizeForStorage((string) ($article->language ?? ''));
        if ($siteId <= 0) {
            return [422, ['error' => 'site_unresolved']];
        }
        $batchId = trim((string) ($input['batch_id'] ?? ''));
        if ($batchId === '' || mb_strlen($batchId) > 64 || ! preg_match('/^[A-Za-z0-9._:-]+$/', $batchId)) {
            return [422, ['error' => 'batch_id_invalid']];
        }
        $events = $input['events'] ?? null;
        $max = max(1, (int) config('semantic_tags.feedback_max_events', 100));
        if (! is_array($events) || $events === [] || count($events) > $max) {
            return [422, ['error' => 'events_invalid']];
        }

        $scope = $this->context->forArticle($article, $siteId, $language);
        $saved = null;
        $signals = [];
        $reasons = [];
        foreach (array_values($events) as $event) {
            $event = is_array($event) ? $event : [];
            [$signal, $reason] = match ((string) ($event['type'] ?? '')) {
                'tag' => $this->tagSignal($event, $scope),
                'phrase' => $this->phraseSignal($event, $scope),
                'link_removed' => $this->linkRemovedSignal($event, $article, $siteId, $language, $scope, $saved),
                default => [null, 'type_invalid'],
            };
            if ($signal === null) {
                $reasons[] = $reason;

                continue;
            }
            $signals[] = $signal;
        }

        try {
            $result = $this->recorder->recordBatch(
                $siteId, $language, (int) $article->id, $userId, $batchId,
                (int) ($input['attempt'] ?? 1), $signals, count($reasons), $reasons,
            );
        } catch (Throwable $e) {
            report($e);

            return [500, ['error' => 'feedback_failed']];
        }

        return [200, [
            'status' => $result['replay'] ? 'replay' : 'ok',
            'applied' => $result['applied'],
            'unchanged' => $result['unchanged'],
            'rejected' => count($reasons),
            'rejected_reasons' => array_values(array_unique($reasons)),
        ]];
    }

    /**
     * Saved + verified link (called by the confirm gate after a successful confirm). Never throws.
     */
    public function recordConfirmedLink(
        SeoArticle $article,
        string $tagLabel,
        string $anchorText,
        int $targetArticleId,
        ?int $replacedTargetArticleId,
        ?int $userId,
    ): void {
        if (! self::enabled()) {
            return;
        }
        try {
            $siteId = (int) ($article->site_id ?? 0);
            $language = ArticleLanguageCode::normalizeForStorage((string) ($article->language ?? ''));
            $scope = $this->context->forArticle($article, $siteId, $language);
            $tagLabel = SemanticTagLabelKey::label($tagLabel);
            $tagKey = SemanticTagLabelKey::of($tagLabel);
            $anchorKey = SemanticTagText::key($anchorText);
            if ($siteId <= 0 || $anchorKey === '' || $targetArticleId <= 0) {
                return;
            }
            $signals = [];
            if ($tagKey !== '') {
                $signals[] = $this->signal(SemanticFeedbackSignal::KIND_TAG_CONTEXT, 'linked', $tagKey, $tagLabel, '', '', [$scope['local'], ...$scope['contexts']]);
                $signals[] = $this->signal(SemanticFeedbackSignal::KIND_TAG_PHRASE, 'linked', $tagKey, $tagLabel, $anchorKey, SemanticTagLabelKey::label($anchorText), [$scope['local'], 'tag']);
            }
            $targets = ['*', ...$scope['contexts']];
            $signals[] = $this->signal(SemanticFeedbackSignal::KIND_ANCHOR_TARGET, 'linked', $anchorKey, SemanticTagLabelKey::label($anchorText), (string) $targetArticleId, '', $targets);
            if ($replacedTargetArticleId !== null && $replacedTargetArticleId > 0 && $replacedTargetArticleId !== $targetArticleId
                && $this->sameScopeArticle($replacedTargetArticleId, $article, $siteId, $language)) {
                $signals[] = $this->signal(SemanticFeedbackSignal::KIND_ANCHOR_TARGET, 'replaced', $anchorKey, SemanticTagLabelKey::label($anchorText), (string) $replacedTargetArticleId, '', $targets);
            }
            $this->recorder->apply($siteId, $language, (int) $article->id, $userId, $signals);
        } catch (Throwable $e) {
            report($e); // feedback never fails the confirm
        }
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array{contexts: list<string>, local: string}  $scope
     * @return array{0: array<string, mixed>|null, 1: string}
     */
    private function tagSignal(array $event, array $scope): array
    {
        $label = SemanticTagLabelKey::label((string) ($event['tag_label'] ?? ''));
        $key = SemanticTagLabelKey::of($label);
        $state = (string) ($event['state'] ?? '');
        if ($key === '' || mb_strlen($label) > 120) {
            return [null, 'tag_label_invalid'];
        }
        if (! in_array($state, self::TAG_STATES, true)) {
            return [null, 'state_invalid'];
        }

        return [$this->signal(SemanticFeedbackSignal::KIND_TAG_CONTEXT, $state, $key, $label, '', '', [$scope['local'], ...$scope['contexts']]), ''];
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array{contexts: list<string>, local: string}  $scope
     * @return array{0: array<string, mixed>|null, 1: string}
     */
    private function phraseSignal(array $event, array $scope): array
    {
        $label = SemanticTagLabelKey::label((string) ($event['tag_label'] ?? ''));
        $tagKey = SemanticTagLabelKey::of($label);
        $phrase = SemanticTagLabelKey::label((string) ($event['phrase'] ?? ''));
        $phraseKey = SemanticTagText::key($phrase);
        $state = (string) ($event['state'] ?? '');
        if ($tagKey === '' || mb_strlen($label) > 120) {
            return [null, 'tag_label_invalid'];
        }
        if (! in_array($state, self::PHRASE_STATES, true)) {
            return [null, 'state_invalid'];
        }
        // Same quality rule as confirm (length, ≤ 8 tokens, not digits / boilerplate / generic). A removed phrase
        // is learned only for THIS tag; it is never treated as a meaningless phrase site-wide.
        if ($phraseKey === '' || ($state !== 'none' && ! SemanticTagConfirmGate::storablePhrase($phraseKey))) {
            return [null, 'phrase_quality'];
        }

        return [$this->signal(SemanticFeedbackSignal::KIND_TAG_PHRASE, $state, $tagKey, $label, $phraseKey, $phrase, [$scope['local'], 'tag']), ''];
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array{contexts: list<string>, local: string}  $scope
     * @return array{0: array<string, mixed>|null, 1: string}
     */
    private function linkRemovedSignal(array $event, SeoArticle $article, int $siteId, string $language, array $scope, ?SeoArticle &$saved): array
    {
        $anchor = SemanticTagLabelKey::label((string) ($event['anchor_text'] ?? ''));
        $anchorKey = SemanticTagText::key($anchor);
        $hrefKey = SeoSuggestionUrlNormalizer::normalize(trim((string) ($event['href'] ?? '')));
        $version = filter_var($event['document_version'] ?? null, FILTER_VALIDATE_INT);
        if ($anchorKey === '' || $hrefKey === '') {
            return [null, 'link_invalid'];
        }
        $saved ??= SeoArticle::query()->whereKey((int) $article->id)->first() ?? $article;
        if ($version === false || $version < 1 || (int) ($saved->document_version ?? 1) < $version) {
            return [null, 'document_version_behind']; // only after the removal was saved
        }
        if (SemanticTagConfirmGate::linkInHtml((string) ($saved->body ?? ''), $hrefKey, $anchorKey)) {
            return [null, 'link_still_saved'];
        }
        $targetId = $this->targetForHref($hrefKey, $siteId, $language, (int) $article->id);
        if ($targetId === null) {
            return [null, 'target_unresolved']; // external / other site / not an article: nothing to learn
        }

        return [$this->signal(SemanticFeedbackSignal::KIND_ANCHOR_TARGET, 'removed', $anchorKey, $anchor, (string) $targetId, '', ['*', ...$scope['contexts']]), ''];
    }

    private function targetForHref(string $hrefKey, int $siteId, string $language, int $sourceId): ?int
    {
        $path = (string) parse_url('http://x/'.ltrim((string) preg_replace('#^[a-z]+://[^/]+#i', '', $hrefKey), '/'), PHP_URL_PATH);
        $tail = trim((string) basename(rtrim($path, '/')));
        if ($tail === '') {
            return null;
        }
        $rows = DB::connection(self::CONNECTION)->table('article_meta as m')
            ->join('articles as a', 'a.id', '=', 'm.article_id')
            ->where('m.meta_key', 'wp_permalink')->where('m.meta_value', 'like', '%'.addcslashes($tail, '%_\\').'%')
            ->where('a.site_id', $siteId)->whereNull('a.deleted_at')->where('a.id', '!=', $sourceId)
            ->limit(20)->get(['a.id', 'a.language', 'm.meta_value']);
        foreach ($rows as $row) {
            if (SeoSuggestionUrlNormalizer::normalize(trim((string) $row->meta_value)) === $hrefKey
                && ArticleLanguageCode::normalize((string) ($row->language ?? '')) === $language) {
                return (int) $row->id;
            }
        }

        return null;
    }

    private function sameScopeArticle(int $id, SeoArticle $source, int $siteId, string $language): bool
    {
        $target = SeoArticle::query()->whereKey($id)->first();

        return $target instanceof SeoArticle && (int) $target->id !== (int) $source->id
            && (int) $target->site_id === $siteId
            && ArticleLanguageCode::normalize((string) ($target->language ?? '')) === $language;
    }

    /**
     * @param  list<string>  $contexts
     * @return array<string, mixed>
     */
    private function signal(string $kind, string $state, string $subject, string $subjectLabel, string $object, string $objectLabel, array $contexts): array
    {
        return [
            'kind' => $kind,
            'state' => $state,
            'subject_key' => $subject,
            'subject_label' => $subjectLabel,
            'object_key' => $object,
            'object_label' => $objectLabel,
            'contexts' => array_values(array_unique(array_filter($contexts))),
        ];
    }
}
