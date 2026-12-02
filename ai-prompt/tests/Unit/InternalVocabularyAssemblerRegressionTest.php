<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use App\Models\Site;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Services\SiteDomainPromptContextService;
use Omnichannel\Addons\AiPrompt\Services\Vocabulary\InternalVocabularyAssembler;
use Omnichannel\Addons\AiPrompt\Support\Vocabulary\VocabularyMarkdownCodec;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentGenerationInputService;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularySystemTagService;
use ReflectionClass;
use Tests\TestCase;

final class InternalVocabularyAssemblerRegressionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $connection = (new Site)->getConnectionName();
        Schema::connection($connection)->dropIfExists('sites');
        Schema::connection($connection)->create('sites', function (Blueprint $table): void {
            $table->id();
            $table->string('domain');
            $table->softDeletes();
            $table->timestamps();
        });

        app()->instance(SiteDomainPromptContextService::class, SiteDomainPromptContextService::withTestPayload([
            'company_short_identity' => 'Acme Industrial',
            'links' => [
                ['keyword' => 'precision metal fabrication', 'link' => 'https://example.test/fabrication'],
            ],
        ]));
    }

    public function test_non_empty_business_data_survives_core_schema_check_for_generator_and_external_agent(): void
    {
        $site = Site::query()->create(['domain' => 'example.test']);
        $context = ['site_id' => (int) $site->id];
        $variables = ['focus_keyword' => 'industrial fabrication'];

        $assembler = app(InternalVocabularyAssembler::class);
        $groups = $assembler->assemble($context, $variables);

        self::assertSame(['industrial fabrication'], $groups['Semantic keywords']);
        self::assertSame(['industrial fabrication'], $groups['Salient keywords']);
        self::assertSame(['precision metal fabrication'], $groups['Relevant entities']);
        self::assertSame(['Acme Industrial'], $groups['Holonymy']);

        $external = (new ReflectionClass(ExternalAgentGenerationInputService::class))->newInstanceWithoutConstructor();
        $externalVocabulary = $external->internalVocabulary([
            'variables' => $variables,
            'article' => null,
            'site_id' => (int) $site->id,
            'error' => null,
        ]);

        self::assertEqualsCanonicalizing(
            $groups,
            app(VocabularyMarkdownCodec::class)->parse($externalVocabulary['markdown']),
        );
    }

    public function test_assembler_falls_back_to_content_matched_vocabulary_system_tags(): void
    {
        $src = (string) file_get_contents(
            (string) (new ReflectionClass(InternalVocabularyAssembler::class))->getFileName(),
        );

        self::assertStringContainsString('groupsFromVocabularySystemTagsMatchingArticle', $src);
        self::assertStringContainsString('VocabularySystemTagService', $src);
        self::assertStringContainsString('phrasesForSite', $src);
        self::assertStringContainsString('mb_stripos', $src);
        self::assertStringContainsString('article->body', $src);
        self::assertStringNotContainsString('groupsFromVocabularySystemTags($siteId)', $src);
        self::assertTrue(class_exists(VocabularySystemTagService::class));
    }
}
