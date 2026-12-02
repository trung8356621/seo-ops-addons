<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Omnichannel\Addons\Content\Services\ArticleEditorLinksPayloadService;
use Omnichannel\Addons\Content\Services\ArticleEditorSeoPayloadService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Source/contract tests only (no DB, no app()) — asserts the Links panel never
 * routes through the heavy ArticleEditorSeoPayloadService::forArticle() bundle
 * and that suggestions are computed via ONE suggestBundle() pass, not four
 * separate suggest()/suggestCatalog()/suggestExternal()/suggestExternalCatalog() calls.
 */
final class ArticleEditorLinksPayloadServiceTest extends TestCase
{
    public function test_base_extracts_links_without_suggestion_or_domain_list_computation(): void
    {
        $ref = new ReflectionClass(ArticleEditorLinksPayloadService::class);
        $source = (string) file_get_contents((string) $ref->getFileName());
        $body = $this->methodBody(ArticleEditorLinksPayloadService::class, 'base');

        self::assertStringContainsString(
            'use Omnichannel\\Addons\\Seo\\Services\\DomainCtaEditorService;',
            $source,
        );
        self::assertStringContainsString('resolveExtractedLinks', $body);
        self::assertStringContainsString('DomainCtaEditorService', $body);
        // Task 2B: "Link list domain" and "main domain suggestions" were removed from the Links panel.
        self::assertStringNotContainsString('DomainLinkListEditorService', $body);
        self::assertStringNotContainsString('mainDomainSuggestions', $body);
        self::assertStringContainsString("'domain_link_list' => []", $body);
        self::assertStringContainsString("'domain_link_list_catalog' => []", $body);
        self::assertStringContainsString("'main_domain_suggestions' => []", $body);
        self::assertStringContainsString("'suggested_internal_links' => []", $body);
        self::assertStringContainsString("'suggested_external_links' => []", $body);
        self::assertStringNotContainsString("'suggested_orphan_links'", $body);

        self::assertStringNotContainsString('suggestionService', $body);
        self::assertStringNotContainsString('suggestBundle', $body);
    }

    public function test_with_suggestions_uses_v2_not_the_legacy_bundle(): void
    {
        $body = $this->methodBody(ArticleEditorLinksPayloadService::class, 'withSuggestions');

        self::assertStringNotContainsString('suggestBundle(', $body);
        self::assertStringContainsString('mergeSemanticSuggestions', $body);
        self::assertStringNotContainsString('withOrphanSuggestions', $body);
        self::assertStringNotContainsString('->suggestCatalog(', $body);
        self::assertStringNotContainsString('->suggestExternal(', $body);
        self::assertStringNotContainsString('->suggestExternalCatalog(', $body);
    }

    public function test_link_assistant_first_pass_is_lexical_only_without_semantic_fallback(): void
    {
        $source = (string) file_get_contents(
            (string) (new ReflectionClass(ArticleEditorLinksPayloadService::class))->getFileName(),
        );
        $lexicalBody = $this->methodBody(ArticleEditorLinksPayloadService::class, 'suggestLexicalOnly');
        $semanticBody = $this->methodBody(ArticleEditorLinksPayloadService::class, 'suggestSemanticOnly');
        $mergeBody = $this->methodBody(ArticleEditorLinksPayloadService::class, 'mergeSemanticSuggestions');
        $fallbackBody = $this->methodBody(ArticleEditorLinksPayloadService::class, 'withFallbackOnly');

        self::assertStringContainsString('ArticleInternalLinkLexicalSuggester', $source);
        self::assertStringContainsString('ArticleInternalLinkLexicalSuggester::class', $lexicalBody);
        self::assertStringNotContainsString('InternalLinkV2Suggester::class', $lexicalBody);
        self::assertStringContainsString('InternalLinkV2Suggester::class', $semanticBody);
        self::assertStringContainsString('suggestLexicalOnly', $mergeBody);
        self::assertStringNotContainsString('suggestSemanticOnly', $mergeBody);
        self::assertStringContainsString('suggestSemanticOnly', $fallbackBody);
        self::assertStringContainsString("['suggestion_source'] = 'lexical_search'", $lexicalBody);
        self::assertStringContainsString("['suggestion_source'] = 'semantic_v2'", $semanticBody);
        self::assertStringContainsString("['suggestions_exhausted'] = false", $mergeBody);
    }

    public function test_service_never_calls_seo_payload_bundle(): void
    {
        $ref = new ReflectionClass(ArticleEditorLinksPayloadService::class);
        $source = (string) file_get_contents((string) $ref->getFileName());

        // Docblock may mention ArticleEditorSeoPayloadService; code must not call it.
        self::assertStringNotContainsString('app(ArticleEditorSeoPayloadService', $source);
        self::assertDoesNotMatchRegularExpression(
            '/^use\s+.+\\\\ArticleEditorSeoPayloadService\s*;/m',
            $source,
        );
        self::assertStringNotContainsString('forEditorBootstrap(', $source);
    }

    public function test_for_article_does_not_call_the_legacy_suggestion_bundle(): void
    {
        $body = $this->methodBody(ArticleEditorSeoPayloadService::class, 'forArticle');

        self::assertStringNotContainsString('suggestBundle(', $body);
        self::assertStringNotContainsString('ArticleInternalLinkSuggestionService', $body);
        self::assertStringContainsString('DomainLinkListEditorService', $body);
    }

    private function methodBody(string $class, string $method): string
    {
        $ref = new ReflectionClass($class);
        $m = $ref->getMethod($method);
        $lines = explode("\n", (string) file_get_contents((string) $ref->getFileName()));

        return implode("\n", array_slice(
            $lines,
            $m->getStartLine() - 1,
            $m->getEndLine() - $m->getStartLine() + 1,
        ));
    }
}
