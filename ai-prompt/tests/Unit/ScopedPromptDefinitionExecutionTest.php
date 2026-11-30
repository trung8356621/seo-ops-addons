<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Models\PromptResult;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\Services\PromptExecutionPersistence;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Omnichannel\Addons\AiPrompt\Services\PromptVersionService;
use Omnichannel\Addons\AiPrompt\Services\ScopedPromptDefinitionResolver;
use Omnichannel\Addons\AiPrompt\Services\SeoPromptPartsCompiler;
use Omnichannel\Addons\AiPrompt\Services\WritingMultiplePassStepPlanner;
use Omnichannel\Addons\AiPrompt\Services\WritingSectionPromptCompiler;
use Omnichannel\Addons\Content\Services\OutlineStructuredRowsNormalizer;
use Omnichannel\Addons\ContentProjects\Support\ContentProjectRunSettings;
use ReflectionClass;
use Tests\TestCase;

final class ScopedPromptDefinitionExecutionTest extends TestCase
{
    private string $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = (new SeoPrompt())->getConnectionName() ?: config('database.default');
        $schema = Schema::connection($this->connection);
        foreach (['prompt_results', 'prompt_versions', 'prompts', 'wp_options'] as $table) {
            $schema->dropIfExists($table);
        }
        $schema->create('prompts', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->longText('markdown_content');
            $table->string('hook_key')->nullable();
            $table->string('hook_version')->nullable();
            $table->json('hook_settings')->nullable();
            $table->json('settings')->nullable();
            $table->json('variables')->nullable();
            $table->string('tools')->nullable();
            $table->unsignedBigInteger('current_prompt_version_id')->nullable();
            $table->boolean('is_active')->default(false);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        $schema->create('prompt_versions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('prompt_id');
            $table->string('version_label')->nullable();
            $table->unsignedInteger('sequence')->default(1);
            $table->longText('markdown_content');
            $table->string('hook_key')->nullable();
            $table->string('hook_version')->nullable();
            $table->json('hook_settings')->nullable();
            $table->json('settings')->nullable();
            $table->string('tools')->nullable();
            $table->json('variables')->nullable();
            $table->string('content_fingerprint')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        $schema->create('prompt_results', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('prompt_id')->nullable();
            $table->unsignedBigInteger('prompt_version_id')->nullable();
            $table->string('canonical_prompt_key')->nullable();
            $table->string('stage')->nullable();
            $table->json('input_snapshot')->nullable();
            $table->string('compiled_prompt_hash')->nullable();
        });
        $schema->create('wp_options', function (Blueprint $table): void {
            $table->id();
            $table->string('option_name')->nullable();
            $table->longText('option_value')->nullable();
            $table->string('autoload')->nullable();
        });

        $this->seedDefinitions();
    }

    public function test_two_arms_snapshot_exact_versions_without_mutating_active_definitions(): void
    {
        $resolver = new ScopedPromptDefinitionResolver();
        $armA = $resolver->snapshotFromInput([
            ScopedPromptDefinitionResolver::OUTLINE_VERSION_INPUT => 66,
            ScopedPromptDefinitionResolver::WRITING_VERSION_INPUT => 64,
        ]);
        $armB = $resolver->snapshotFromInput([
            ScopedPromptDefinitionResolver::OUTLINE_VERSION_INPUT => 166,
            ScopedPromptDefinitionResolver::WRITING_VERSION_INPUT => 164,
        ]);

        self::assertSame(66, $armA['outline']['prompt_version_id']);
        self::assertSame(64, $armA['writing']['prompt_version_id']);
        self::assertSame('911f9a4fe4c482db5fefe70cb56edef372d6a198df92b93608f5dd4d1c5ffbea', $armA['outline']['content_sha256']);
        self::assertSame('25f5d2af40ab582cde10391df85f347ae96246025f0d4e12960f35259052241f', $armA['writing']['content_sha256']);
        self::assertSame('7d6de98b9d5be0269faeda30fe6c91a752b3d936da0154307e31538d216e1253', $armB['outline']['content_sha256']);
        self::assertSame('47a88ac10f8ff11f5e44cde3fa5a8df7759742ab232e39c5999b7ac0a6c2a173', $armB['writing']['content_sha256']);
        self::assertNotSame($armA, $armB);

        $settings = ContentProjectRunSettings::snapshotForRun([
            ScopedPromptDefinitionResolver::SNAPSHOT_KEY => $armB,
        ]);
        self::assertSame($armB, $settings[ScopedPromptDefinitionResolver::SNAPSHOT_KEY]);
        self::assertSame($armB, ContentProjectRunSettings::snapshotForRun($settings)[ScopedPromptDefinitionResolver::SNAPSHOT_KEY]);
        self::assertSame(64, DB::connection($this->connection)->table('prompts')->where('id', 5)->value('current_prompt_version_id'));
        self::assertSame(66, DB::connection($this->connection)->table('prompts')->where('id', 22)->value('current_prompt_version_id'));
    }

    public function test_b3_and_a2_compile_through_canonical_compilers_with_vocabulary_subset(): void
    {
        $resolver = new ScopedPromptDefinitionResolver();
        $snapshot = $resolver->snapshotFromInput([
            ScopedPromptDefinitionResolver::OUTLINE_VERSION_INPUT => 166,
            ScopedPromptDefinitionResolver::WRITING_VERSION_INPUT => 164,
        ]);
        $outlinePrompt = $resolver->promptForScope($snapshot, 'outline');
        $writingPrompt = $resolver->promptForScope($snapshot, 'writing');
        self::assertInstanceOf(SeoPrompt::class, $outlinePrompt);
        self::assertInstanceOf(SeoPrompt::class, $writingPrompt);

        $runner = $this->runner();
        $compiledOutline = $runner->compilePrompt($outlinePrompt, [
            'input' => 'in logo trên vải',
            'article_length' => '1200',
        ]);
        self::assertStringContainsString('Identify the reader’s main question or decision.', $compiledOutline);
        self::assertStringNotContainsString('{{input}}', $compiledOutline);

        $outline = "# In logo\n\n[MỞ BÀI — KHÔNG HEADING]\nSố từ mục tiêu: 100\nGợi ý triển khai: Nêu nhu cầu.\n\n## In logo cotton\nSố từ mục tiêu: 500\nGợi ý triển khai: Giải thích cách kiểm tra cotton.";
        $rows = (new OutlineStructuredRowsNormalizer())->normalize($outline);
        $unit = (new WritingMultiplePassStepPlanner())->planFromRows($rows, 600)->units[0];
        $compiledWriting = (new WritingSectionPromptCompiler($runner))->compile(
            $writingPrompt,
            [
                'input' => $outline,
                'article_outline' => $outline,
                'title' => 'In logo trên vải',
                'language' => 'Vietnamese',
                'article_vocabulary' => "- in logo cotton\n- xử lý bề mặt cotton\n- kính thiên văn",
            ],
            $unit,
        );
        self::assertStringContainsString('Answer what the reader needs to know or decide.', $compiledWriting);
        self::assertStringContainsString('=== CURRENT OUTLINE SLICE ===', $compiledWriting);
        self::assertStringContainsString('=== SUGGESTED VOCABULARY — GUIDANCE ONLY ===', $compiledWriting);
        self::assertStringNotContainsString('kính thiên văn', $compiledWriting);
        self::assertSame(164, $writingPrompt->getAttribute('scoped_prompt_version_id'));
    }

    public function test_history_persistence_uses_scoped_version_instead_of_current_version(): void
    {
        $result = new PromptResult();
        $result->prompt_id = 105;
        $snapshot = [
            'variables' => ['scoped_prompt_version_id' => 164],
            'hook_key' => 'article.content.generate',
        ];

        (new PromptExecutionPersistence(new PromptVersionService()))->fillExecutionColumns($result, $snapshot);

        self::assertSame(164, $result->prompt_version_id);
        self::assertSame('article.content.generate', $result->canonical_prompt_key);
    }

    private function seedDefinitions(): void
    {
        $r4 = (string) file_get_contents(__DIR__.'/../Fixtures/writing-prompt-definition-5-r4.md');
        $r2 = (string) file_get_contents(__DIR__.'/../Fixtures/outline-prompt-definition-22-28.11.26-r2.md');
        $a2 = (string) file_get_contents(__DIR__.'/../Fixtures/writing-prompt-candidate-a2-en.md');
        $b3 = (string) file_get_contents(__DIR__.'/../Fixtures/outline-prompt-candidate-b3-en.md');
        $now = now();
        foreach ([
            [5, 64, 'article.content.generate', $r4, true],
            [22, 66, 'article.outline.structure.generate', $r2, true],
            [105, 164, 'article.content.generate', $a2, false],
            [122, 166, 'article.outline.structure.generate', $b3, false],
        ] as [$promptId, $versionId, $hook, $markdown, $active]) {
            DB::connection($this->connection)->table('prompts')->insert([
                'id' => $promptId,
                'name' => "Prompt {$promptId}",
                'markdown_content' => $markdown,
                'hook_key' => $hook,
                'hook_version' => '0.1.0',
                'tools' => 'default',
                'current_prompt_version_id' => $versionId,
                'is_active' => $active,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::connection($this->connection)->table('prompt_versions')->insert([
                'id' => $versionId,
                'prompt_id' => $promptId,
                'version_label' => "fixture-{$versionId}",
                'sequence' => 1,
                'markdown_content' => $markdown,
                'hook_key' => $hook,
                'hook_version' => '0.1.0',
                'tools' => 'default',
                'content_fingerprint' => hash('sha256', $markdown),
                'created_at' => $now,
            ]);
        }
    }

    private function runner(): PromptRunnerService
    {
        $reflection = new ReflectionClass(PromptRunnerService::class);
        /** @var PromptRunnerService $runner */
        $runner = $reflection->newInstanceWithoutConstructor();
        $property = $reflection->getProperty('partsCompiler');
        $property->setAccessible(true);
        $property->setValue($runner, new SeoPromptPartsCompiler());

        return $runner;
    }
}
