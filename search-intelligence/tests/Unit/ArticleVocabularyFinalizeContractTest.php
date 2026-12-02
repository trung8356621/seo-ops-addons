<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Services\CreateArticlesFromTaskService;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\ArticleVocabularyFinalizeService;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularySystemTagService;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordIntelligence\KeywordTag;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ArticleVocabularyFinalizeContractTest extends TestCase
{
    public function test_finalize_service_gates_cleanup_on_persistence_success(): void
    {
        $src = (string) file_get_contents(
            (string) (new ReflectionClass(ArticleVocabularyFinalizeService::class))->getFileName(),
        );

        self::assertStringContainsString('persistInventoryAndCleanupMeta', $src);
        self::assertStringContainsString('persistGroupsAndCleanupMeta', $src);
        self::assertStringContainsString('no_article_vocabulary_meta', $src);
        self::assertStringContainsString('persisted_and_cleaned', $src);
        self::assertStringContainsString('ingestion_unavailable', $src);
        self::assertStringContainsString('persistence_partial_no_stamp', $src);
        self::assertStringContainsString('persistence_errors', $src);
        self::assertStringContainsString('ensureMetaWritten', $src);
        self::assertStringContainsString('->delete()', $src);
        self::assertStringNotContainsString('is_anchor_candidate', $src);
        self::assertStringNotContainsString('KeywordFocusAttach', $src);
    }

    public function test_content_project_hooks_finalize_after_article_success_only(): void
    {
        $src = (string) file_get_contents(
            (string) (new ReflectionClass(CreateArticlesFromTaskService::class))->getFileName(),
        );

        self::assertStringContainsString('finalizeArticleVocabularyPersistence', $src);
        self::assertStringContainsString('ArticleVocabularyFinalizeService', $src);
        self::assertStringContainsString('if ($requireContent)', $src);
    }

    public function test_external_agent_reuses_finalize_after_article_success(): void
    {
        $src = (string) file_get_contents(
            (string) (new ReflectionClass(
                \Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentResultWriteService::class
            ))->getFileName(),
        );

        self::assertStringContainsString('finalizeVocabularyPersistenceAfterArticleSuccess', $src);
        self::assertStringContainsString('persistGroupsAndCleanupMeta', $src);
        self::assertStringContainsString('VocabularyMarkdownCodec', $src);
        self::assertStringContainsString('ArticleVocabularyFinalizeService', $src);
        self::assertStringNotContainsString('ingestFromVocabularyGroups(', $src);
    }

    public function test_system_tag_vocabulary_meta_key_and_ui_constant(): void
    {
        self::assertSame('site.3.system_tag.vocabulary', KeywordMetaKey::siteSystemTagVocabulary(3));
        self::assertSame('vocabulary', KeywordTag::VOCABULARY);
        self::assertSame('1', VocabularySystemTagService::META_VALUE);
        self::assertNotContains(KeywordTag::VOCABULARY, KeywordTag::primarySeo());
    }
}
