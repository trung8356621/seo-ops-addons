<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\InternalLink\SemanticTag;

use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Support\ArticleLanguageCode;
use Omnichannel\Addons\SearchIntelligence\Models\SeoSemanticTag;
use Omnichannel\Addons\SearchIntelligence\Models\SeoSemanticTagKeyword;
use Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\SemanticTagConfirmationService;
use Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\SemanticTagLabelKey;
use Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\SemanticTagScopeException;
use Omnichannel\Addons\Seo\Support\AnchorPhraseQuality;
use Omnichannel\Addons\Seo\Support\SeoSuggestionUrlNormalizer;
use Throwable;

/**
 * Task 2A confirm: server-side checks before any write. Client data is not trusted:
 * - document_version must already be saved (409 document_version_behind otherwise),
 * - the link (href + anchor) must exist in the SAVED body (422 link_not_persisted),
 * - target_article_id must be a same site + language article whose permalink is the href (422 target_mismatch),
 * - persisted_tag_id must belong to the same site + language (422 site_or_language_mismatch),
 * - the anchor must be one of the group phrases; each phrase must occur in the saved body (others are skipped).
 * After a successful confirm the link is recorded as behavioral feedback (SemanticTagFeedbackGate, flag-gated);
 * `link.replaced_target_article_id` (optional) marks the saved target this link replaced (preference signal).
 */
final class SemanticTagConfirmGate
{
    public function __construct(
        private readonly ArticleTagCandidateExtractor $extractor,
        private readonly SemanticTagConfirmationService $confirmation,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function confirm(SeoArticle $article, array $input, ?int $userId): array
    {
        $article = SeoArticle::query()->whereKey((int) $article->id)->first() ?? $article; // fresh saved state
        $siteId = (int) ($article->site_id ?? 0);
        $language = ArticleLanguageCode::normalizeForStorage((string) ($article->language ?? ''));
        if ($siteId <= 0) {
            return [422, ['error' => 'site_unresolved']];
        }

        $version = filter_var($input['document_version'] ?? null, FILTER_VALIDATE_INT);
        if ($version === false || $version < 1) {
            return [422, ['error' => 'document_version_required']];
        }
        $saved = (int) ($article->document_version ?? 1);
        if ($saved < $version) {
            return [409, ['error' => 'document_version_behind', 'document_version' => $saved]];
        }

        $link = is_array($input['link'] ?? null) ? $input['link'] : [];
        $href = trim((string) ($link['href'] ?? ''));
        $anchorKey = SemanticTagText::key((string) ($link['anchor_text'] ?? ''));
        $targetId = filter_var($link['target_article_id'] ?? null, FILTER_VALIDATE_INT);
        if ($href === '' || $anchorKey === '' || $targetId === false || $targetId <= 0) {
            return [422, ['error' => 'link_invalid']];
        }

        $tag = is_array($input['tag'] ?? null) ? $input['tag'] : [];
        $persistedTagId = filter_var($tag['persisted_tag_id'] ?? null, FILTER_VALIDATE_INT);
        $persistedTagId = $persistedTagId === false || $persistedTagId <= 0 ? null : $persistedTagId;
        $label = SemanticTagLabelKey::label((string) ($tag['label'] ?? ''));
        $phrases = [];
        foreach (array_slice((array) ($tag['phrases'] ?? []), 0, max(1, (int) config('semantic_tags.confirm_max_phrases', 30))) as $item) {
            $text = is_array($item) ? (string) ($item['phrase'] ?? '') : (string) $item;
            $source = is_array($item) ? (string) ($item['source'] ?? '') : '';
            // The editor client marks phrases it added as 'user'; the membership stores 'user_added'.
            $source = $source === 'user' ? SeoSemanticTagKeyword::SOURCE_USER_ADDED : $source;
            $key = SemanticTagText::key($text);
            if ($key !== '' && ! isset($phrases[$key])) {
                $phrases[$key] = ['phrase' => SemanticTagLabelKey::label($text), 'source' => $source];
            }
        }
        if (! isset($phrases[$anchorKey])) {
            return [422, ['error' => 'anchor_not_in_group']];
        }
        if ($label === '' && $persistedTagId === null) {
            return [422, ['error' => 'label_required']];
        }

        // Target consistency: same site + language article whose permalink is the href.
        $target = SeoArticle::query()->whereKey($targetId)->first();
        if (! $target instanceof SeoArticle || (int) $target->id === (int) $article->id) {
            return [422, ['error' => 'target_mismatch']];
        }
        if ((int) $target->site_id !== $siteId
            || ArticleLanguageCode::normalize((string) ($target->language ?? '')) !== $language) {
            return [422, ['error' => 'site_or_language_mismatch']];
        }
        $permalink = trim((string) DB::connection('omi_seo_ai')->table('article_meta')
            ->where('article_id', (int) $target->id)->where('meta_key', 'wp_permalink')->value('meta_value'));
        $hrefKey = SeoSuggestionUrlNormalizer::normalize($href);
        if ($permalink === '' || $hrefKey === '' || SeoSuggestionUrlNormalizer::normalize($permalink) !== $hrefKey) {
            return [422, ['error' => 'target_mismatch']];
        }

        // Link must be persisted in the saved body (never trust the client's editor state).
        $body = (string) ($article->body ?? '');
        if (! $this->linkPersisted($body, $hrefKey, $anchorKey)) {
            return [422, ['error' => 'link_not_persisted']];
        }

        // Phrases must occur in the saved article (linked or not); quality guard on new phrases.
        $occ = $this->extractor->occurrences($body, array_column($phrases, 'phrase'));
        $accepted = [];
        $skipped = [];
        foreach ($phrases as $key => $item) {
            $o = $occ[$key] ?? null;
            $present = $o !== null && ($o['occurrence_count'] + $o['linked_occurrences']) > 0;
            if (! $present || ! self::storablePhrase($key)) {
                $skipped[] = ['phrase' => $item['phrase'], 'reason' => $present ? 'phrase_quality' : 'phrase_not_in_article'];

                continue;
            }
            $accepted[] = $item;
        }
        if (! in_array($anchorKey, array_map(static fn (array $i): string => SemanticTagText::key($i['phrase']), $accepted), true)) {
            return [422, ['error' => 'anchor_not_in_group']];
        }

        try {
            $result = $this->confirmation->confirm($siteId, $language, (int) $article->id, $userId, $label, $persistedTagId, $accepted);
        } catch (SemanticTagScopeException $e) {
            return [422, ['error' => $e->getMessage()]];
        } catch (\InvalidArgumentException $e) {
            return [422, ['error' => 'invalid_tag', 'message' => $e->getMessage()]];
        } catch (Throwable $e) {
            report($e);

            return [500, ['error' => 'confirm_failed']];
        }

        // Behavioral Learning V1: the saved + verified link is the strongest signal (Save ACK path only).
        $replaced = filter_var($link['replaced_target_article_id'] ?? null, FILTER_VALIDATE_INT);
        app(SemanticTagFeedbackGate::class)->recordConfirmedLink(
            $article,
            $label !== '' ? $label : (string) SeoSemanticTag::query()->whereKey((int) $result['tag_id'])->value('label'),
            (string) ($link['anchor_text'] ?? ''),
            (int) $targetId,
            $replaced === false ? null : (int) $replaced,
            $userId,
        );

        return [200, $result + ['skipped_phrases' => $skipped, 'document_version' => $saved]];
    }

    public static function storablePhrase(string $key): bool
    {
        $tokens = substr_count($key, ' ') + 1;

        return mb_strlen($key) >= 2 && mb_strlen($key) <= 120 && $tokens <= 8
            && ! SemanticTagText::allDigits($key)
            && ! SemanticTagText::isBoilerplate(explode(' ', $key))
            && ! AnchorPhraseQuality::isGenericPhrase($key);
    }

    private function linkPersisted(string $html, string $hrefKey, string $anchorKey): bool
    {
        return self::linkInHtml($html, $hrefKey, $anchorKey);
    }

    /** Is an anchor with this (normalized) href and whole text key present in non-heading body content? */
    public static function linkInHtml(string $html, string $hrefKey, string $anchorKey): bool
    {
        foreach ((new ArticleBlockParser())->parse($html) as $block) {
            if ($block['heading']) {
                continue;
            }
            $pieces = $block['pieces'];
            // contiguous linked pieces with the same href form one anchor (e.g. <a>khóa <b>kéo</b></a>)
            $text = '';
            $current = null;
            foreach ($pieces as $i => $piece) {
                $pieceHref = $piece['linked'] ? SeoSuggestionUrlNormalizer::normalize($piece['href']) : null;
                if ($pieceHref !== null && $pieceHref === $current) {
                    $text .= ' '.$piece['text'];
                } else {
                    if ($current === $hrefKey && SemanticTagText::key($text) === $anchorKey) {
                        return true;
                    }
                    $current = $pieceHref;
                    $text = $pieceHref !== null ? $piece['text'] : '';
                }
            }
            if ($current === $hrefKey && SemanticTagText::key($text) === $anchorKey) {
                return true;
            }
        }

        return false;
    }
}
