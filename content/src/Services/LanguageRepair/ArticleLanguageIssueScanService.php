<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\LanguageRepair;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoArticleLanguageIssue;
use Omnichannel\Addons\Content\Support\ArticleLanguageCode;

final class ArticleLanguageIssueScanService
{
    private const BLOCK_TAGS = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'td', 'th'];

    public function __construct(
        private readonly UnexpectedUnicodeScriptDetector $detector,
        private readonly LanguageIssueFeatureFlags $flags,
    ) {}

    /**
     * @param array<string, mixed> $context
     * @return array{scanned: bool, issue_count: int, content_fingerprint: string, scan_uuid: string|null}
     */
    public function scan(SeoArticle $article, string $bodyHtml, array $context = []): array
    {
        $contentFingerprint = hash('sha256', $bodyHtml);
        if (! $this->flags->detectionEnabled()) {
            return ['scanned' => false, 'issue_count' => 0, 'content_fingerprint' => $contentFingerprint, 'scan_uuid' => null];
        }
        if (! $this->flags->storageReady()) {
            throw new \RuntimeException('Language issue storage is unavailable; run the BLR-A migration before scanning.');
        }

        $language = ArticleLanguageCode::normalize((string) (
            $context['language'] ?? $context['content_language'] ?? $article->language ?? 'vi'
        ));
        $language = $language !== '' ? $language : 'vi';
        $protectedTerms = array_values(array_filter(array_merge(
            [(string) ($article->title ?? '')],
            is_array($context['protected_terms'] ?? null) ? $context['protected_terms'] : [],
            is_array($context['brand_terms'] ?? null) ? $context['brand_terms'] : [],
        ), static fn (mixed $value): bool => is_string($value) && trim($value) !== ''));
        $scanUuid = (string) Str::uuid();
        $candidates = $this->detectBlocks($bodyHtml, $language, $protectedTerms);
        $now = now();
        $context = $this->withCarriedProvenance((int) $article->getKey(), $context);

        Cache::lock('content:language-issue-scan:'.(int) $article->getKey(), 15)->block(5, function () use (
            $article,
            $context,
            $language,
            $contentFingerprint,
            $scanUuid,
            $candidates,
            $now,
        ): void {
            DB::connection('omi_seo_ai')->transaction(function () use (
                $article,
                $context,
                $language,
                $contentFingerprint,
                $scanUuid,
                $candidates,
                $now,
            ): void {
                foreach ($candidates as $candidate) {
                $fingerprint = hash('sha256', implode('|', [
                    (string) $article->getKey(),
                    $language,
                    $candidate['locator'],
                    hash('sha256', $candidate['text']),
                    implode(',', $candidate['scripts']),
                ]));
                    SeoArticleLanguageIssue::query()->updateOrCreate(
                    ['issue_fingerprint' => $fingerprint],
                    [
                        'article_id' => (int) $article->getKey(),
                        'site_id' => (int) ($article->site_id ?? 0) ?: null,
                        'target_language' => $language,
                        'routing_owner_type' => (string) ($context['routing_owner_type'] ?? 'site'),
                        'routing_owner_id' => (int) ($context['routing_owner_id'] ?? $article->site_id ?? 0) ?: null,
                        'security_scope' => (string) ($context['security_scope'] ?? 'default'),
                        'block_type' => $candidate['block_type'],
                        'block_locator' => $candidate['locator'],
                        'source_text' => $candidate['text'],
                        'detected_scripts' => $candidate['scripts'],
                        'foreign_tokens' => $candidate['tokens'],
                        'confidence' => 'high',
                        'content_fingerprint' => $contentFingerprint,
                        'last_scan_uuid' => $scanUuid,
                        'generation_run_id' => (int) ($context['project_run_id'] ?? $context['run_id'] ?? 0) ?: null,
                        'prompt_result_id' => (int) ($context['prompt_result_id'] ?? $context['_prompt_result_id'] ?? 0) ?: null,
                        'status' => 'pending',
                        'last_detected_at' => $now,
                    ],
                    );
                }

                SeoArticleLanguageIssue::query()
                    ->where('article_id', (int) $article->getKey())
                    ->where('status', 'pending')
                    ->where('last_scan_uuid', '!=', $scanUuid)
                    ->update([
                        'status' => 'stale',
                        'resolved_at' => $now,
                        'lock_version' => DB::raw('lock_version + 1'),
                        'updated_at' => $now,
                    ]);
            });
        });

        return [
            'scanned' => true,
            'issue_count' => count($candidates),
            'content_fingerprint' => $contentFingerprint,
            'scan_uuid' => $scanUuid,
        ];
    }

    /**
     * Rescan the body exactly as stored in `articles.body` (after any writer canonicalization).
     * Used after post-Writing body mutations (e.g. generated CTA insertion) so block locators
     * and content fingerprints describe the final persisted body.
     *
     * @param array<string, mixed> $context
     * @return array{scanned: bool, issue_count: int, content_fingerprint: string, scan_uuid: string|null}
     */
    public function rescanPersistedBody(SeoArticle $article, array $context = []): array
    {
        $persisted = SeoArticle::query()->whereKey((int) $article->getKey())->first();
        if (! $persisted instanceof SeoArticle) {
            throw new \RuntimeException('Article #'.(int) $article->getKey().' not found for language issue rescan.');
        }

        return $this->scan($persisted, (string) ($persisted->body ?? ''), $context);
    }

    /**
     * Keep generation provenance when a rescan caller (CTA terminal, manual rescan) does not know it:
     * reuse the run / prompt result recorded by the article's latest pending issue.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function withCarriedProvenance(int $articleId, array $context): array
    {
        $hasRun = (int) ($context['project_run_id'] ?? $context['run_id'] ?? 0) > 0;
        $hasPrompt = (int) ($context['prompt_result_id'] ?? $context['_prompt_result_id'] ?? 0) > 0;
        if ($hasRun && $hasPrompt) {
            return $context;
        }

        $previous = SeoArticleLanguageIssue::query()
            ->where('article_id', $articleId)
            ->where('status', 'pending')
            ->where(static function ($query): void {
                $query->whereNotNull('generation_run_id')->orWhereNotNull('prompt_result_id');
            })
            ->orderByDesc('last_detected_at')
            ->orderByDesc('id')
            ->first(['generation_run_id', 'prompt_result_id']);
        if ($previous === null) {
            return $context;
        }
        if (! $hasRun && (int) $previous->generation_run_id > 0) {
            $context['project_run_id'] = (int) $previous->generation_run_id;
        }
        if (! $hasPrompt && (int) $previous->prompt_result_id > 0) {
            $context['prompt_result_id'] = (int) $previous->prompt_result_id;
        }

        return $context;
    }

    /** @param list<string> $protectedTerms @return list<array{block_type: string, locator: string, text: string, scripts: list<string>, tokens: list<string>}> */
    private function detectBlocks(string $html, string $language, array $protectedTerms): array
    {
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument('1.0', 'UTF-8');
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="blr-root">'.$html.'</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($loaded !== true) {
            return [];
        }
        $root = $document->getElementById('blr-root');
        if (! $root instanceof DOMElement) {
            return [];
        }

        $xpath = new DOMXPath($document);
        $nodes = $xpath->query('.//*[self::p or self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6 or self::li or self::td or self::th]', $root);
        if ($nodes === false) {
            return [];
        }

        $blocks = [];
        $ordinals = [];
        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement || $this->insideNestedBlock($node, $root)) {
                continue;
            }
            $tag = strtolower($node->tagName);
            if (! in_array($tag, self::BLOCK_TAGS, true)) {
                continue;
            }
            $ordinals[$tag] = (int) ($ordinals[$tag] ?? 0) + 1;
            $text = trim((string) preg_replace('/\s+/u', ' ', $node->textContent ?? ''));
            if ($text === '') {
                continue;
            }
            $detected = $this->detector->detect($text, $language, [], $protectedTerms);
            if ($detected === []) {
                continue;
            }
            $blocks[] = [
                'block_type' => $tag,
                'locator' => $tag.'['.$ordinals[$tag].']',
                'text' => $text,
                'scripts' => array_values(array_unique(array_column($detected, 'script'))),
                'tokens' => array_values(array_unique(array_column($detected, 'token'))),
            ];
        }

        return $blocks;
    }

    private function insideNestedBlock(DOMElement $node, DOMElement $root): bool
    {
        $parent = $node->parentNode;
        while ($parent instanceof DOMNode && $parent !== $root) {
            if ($parent instanceof DOMElement && in_array(strtolower($parent->tagName), self::BLOCK_TAGS, true)) {
                return true;
            }
            $parent = $parent->parentNode;
        }

        return false;
    }
}
