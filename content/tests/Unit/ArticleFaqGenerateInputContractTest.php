<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookDefinitionLoader;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookDeterministicTemplateRenderer;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookRuntimeRegistry;
use Omnichannel\Addons\AiPrompt\Services\ArticleFaqPromptVariablesService;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Omnichannel\Addons\AiPrompt\Support\FaqPromptSource;
use Omnichannel\Addons\Content\Models\ArticleMeta;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleFaqGeneratorService;
use Tests\TestCase;

/**
 * Internal FAQ Generate Compact Input (Free-first): title + description (Meta → Excerpt) + language,
 * plus the tone the shared Prompt #6 references. Legacy ({{input}} of Prompt #6, unchanged) and the Hook
 * runtime (title / description / language) share one contract; the article body never reaches the
 * compiled prompt. Native Agent and Renew: see ArticleFaqNativeAgentGoldenTest.
 */
final class ArticleFaqGenerateInputContractTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('wp_options');
        Schema::create('wp_options', function (Blueprint $table): void {
            $table->id();
            $table->string('option_name')->unique();
            $table->longText('option_value')->nullable();
            $table->string('autoload')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('wp_options');
        parent::tearDown();
    }

    public function test_internal_variables_hold_only_title_description_language_tone(): void
    {
        $vars = $this->generator()->buildInternalPromptVariables($this->article(body: '<p>'.str_repeat('Body text. ', 3000).'</p>'), [
            'body' => '<p>Editor body</p>', 'tone' => 'Hài hước', 'keyword' => 'balo',
        ]);

        self::assertSame(
            ['input', 'post_title', 'article_description', 'language', 'tone', 'faq_mode', '_hook_key', '_structured_output', '_structured_strategy', FaqPromptSource::OUTPUT_TOKENS_VARIABLE],
            array_keys($vars),
        );
        self::assertSame(
            'FAQ task: '.FaqPromptSource::TASK_COMPACT."\n\n".FaqPromptSource::BODY_START."\nArticle title: Balo chống gù cho bé\nArticle description: Cách chọn balo chống gù nhẹ, vừa vai cho bé.\n".FaqPromptSource::BODY_END,
            $vars['input'],
        );
        self::assertSame('Vietnamese', $vars['language']);
        self::assertSame('Hài hước', $vars['tone'], 'item-run tone kept for Prompt #6 {{tone}}');
        foreach (['post_content', 'content_excerpt', 'site_short_description', 'site_domain', 'focus_keyword', 'existing_faqs'] as $gone) {
            self::assertArrayNotHasKey($gone, $vars, $gone);
        }
        $json = (string) json_encode($vars, JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('Body text', $json);
        self::assertStringNotContainsString('Editor body', $json);
    }

    public function test_long_body_does_not_grow_the_compiled_prompt_and_no_placeholder_is_left(): void
    {
        $runner = app(PromptRunnerService::class);
        $prompt = $this->prompt6();
        $gen = $this->generator();

        $short = $runner->compileForExecution($prompt, $gen->buildInternalPromptVariables($this->article(body: '<p>Ngắn.</p>')));
        $long = $runner->compileForExecution($prompt, $gen->buildInternalPromptVariables($this->article(body: '<p>'.str_repeat('Nội dung rất dài. ', 5000).'</p>')));

        self::assertSame($short, $long);
        self::assertLessThan(3500, mb_strlen($long), 'compiled internal FAQ prompt stays small');
        self::assertDoesNotMatchRegularExpression('/\{\{\s*[A-Za-z0-9_]+\s*\}\}/', $long, 'no unresolved placeholder');
        self::assertStringContainsString("[START_ARTICLE_CONTENT]\nArticle title: Balo chống gù cho bé", $long);
        self::assertMatchesRegularExpression('/Write in Vietnamese\. Tone: \S/u', $long);
        self::assertStringContainsString('FAQ_JSON_OUTPUT_CONTRACT_V1', $long, 'structured JSON contract kept');
        self::assertStringNotContainsString('Nội dung rất dài', $long);
    }

    public function test_article_without_description_builds_from_title(): void
    {
        $vars = $this->generator()->buildInternalPromptVariables($this->article(meta: '', excerpt: ''));
        self::assertSame('', $vars['article_description']);
        self::assertStringContainsString("Article title: Balo chống gù cho bé\n".FaqPromptSource::BODY_END, $vars['input']);
        self::assertStringNotContainsString('Article description', $vars['input']);
        $compiled = app(PromptRunnerService::class)->compileForExecution($this->prompt6(), $vars);
        self::assertDoesNotMatchRegularExpression('/\{\{\s*[A-Za-z0-9_]+\s*\}\}/', $compiled);
    }

    public function test_description_falls_back_to_excerpt_and_is_plain_bounded(): void
    {
        $vars = $this->generator()->buildInternalPromptVariables($this->article(meta: '', excerpt: '<p>Tóm tắt &amp; '.str_repeat('x', 900).'</p>'));
        self::assertStringStartsWith('Tóm tắt & x', $vars['article_description']);
        self::assertLessThanOrEqual(FaqPromptSource::DESCRIPTION_LIMIT + 1, mb_strlen($vars['article_description']));
        self::assertStringNotContainsString('<p>', $vars['input']);
    }

    public function test_legacy_and_hook_share_the_same_input_contract(): void
    {
        $vars = $this->generator()->buildInternalPromptVariables($this->article());
        $hookInput = ArticleFaqGeneratorService::hookInputFromVariables($vars);

        self::assertSame(['title' => 'Balo chống gù cho bé', 'description' => 'Cách chọn balo chống gù nhẹ, vừa vai cho bé.', 'language' => 'Vietnamese'], $hookInput);
        self::assertSame($vars['input'], FaqPromptSource::buildCompact($hookInput['title'], $hookInput['description']));

        $registry = new PromptHookRuntimeRegistry(new PromptHookDefinitionLoader(PromptHookDefinitionLoader::defaultV01Directory(), PromptHookDefinitionLoader::defaultPhase1Directory()));
        $definition = $registry->get('article.faq.generate', '0.1.0');
        self::assertSame(['title', 'description', 'language', 'business_facts'], array_keys($definition->inputSchema->fields));

        $request = app(PromptHookDeterministicTemplateRenderer::class)->render($definition, $hookInput, ['locale_code' => 'vi-VN', 'language_name' => 'Vietnamese'], []);
        $rendered = (string) json_encode($request, JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('Article title: Balo chống gù cho bé', $rendered);
        self::assertStringContainsString('Cách chọn balo chống gù nhẹ', $rendered);
        self::assertStringNotContainsString('content_excerpt', $rendered);
        self::assertDoesNotMatchRegularExpression('/\{\{\s*[A-Za-z0-9_]+\s*\}\}/', $request->system.json_encode($request->messages, JSON_UNESCAPED_UNICODE));
        self::assertStringEndsWith('vừa vai cho bé.', $request->messages[0]['content'], 'no business facts: the prompt is what it was');

        $facts = ArticleFaqGeneratorService::hookInputFromVariables($vars + ['business_facts' => '## Approved business facts (x@1)']);
        $request = app(PromptHookDeterministicTemplateRenderer::class)->render($definition, $facts, ['locale_code' => 'vi-VN', 'language_name' => 'Vietnamese'], []);
        self::assertStringEndsWith('## Approved business facts (x@1)', $request->messages[0]['content']);
    }

    public function test_internal_generate_uses_compact_builder_and_native_keeps_head_builder(): void
    {
        $gen = (string) file_get_contents((string) (new \ReflectionClass(ArticleFaqGeneratorService::class))->getFileName());
        $from = (int) strpos($gen, 'private function runFaqGeneration(');
        $run = substr($gen, $from, (int) strpos($gen, 'public function resolvePromptForCompile(', $from) - $from);

        self::assertStringContainsString('$this->buildInternalPromptVariables($article, $promptContext)', $run);
        self::assertStringContainsString("'input' => self::hookInputFromVariables(\$variables)", $run);
        self::assertStringNotContainsString('content_excerpt', $run);
        self::assertStringNotContainsString('buildPromptVariables(', $run);
        // Native Agent compile path (ExternalAgentSpecializedFeatureService::compileFaq) is unchanged.
        self::assertStringContainsString('$variables = $this->faqPromptVariables->buildForFaqGeneration($article, array_merge(', $gen);
    }

    private function generator(): ArticleFaqGeneratorService
    {
        $generator = (new \ReflectionClass(ArticleFaqGeneratorService::class))->newInstanceWithoutConstructor();
        $vars = app(ArticleFaqPromptVariablesService::class);
        \Closure::bind(function () use ($vars): void {
            $this->faqPromptVariables = $vars;
        }, $generator, ArticleFaqGeneratorService::class)();

        return $generator;
    }

    /** Production Prompt #6 (unchanged by this task). */
    private function prompt6(): SeoPrompt
    {
        $prompt = new SeoPrompt;
        $prompt->forceFill([
            'id' => 6,
            'name' => 'Tạo FAQ',
            'markdown_content' => (string) file_get_contents(dirname(__DIR__).'/Fixtures/faq/prompt6_production.md'),
            'hook_key' => 'article.faq.generate',
            'tools' => 'default',
        ]);

        return $prompt;
    }

    private function article(
        string $body = '<p>Body</p>',
        string $meta = 'Cách chọn balo chống gù nhẹ, vừa vai cho bé.',
        string $excerpt = 'Excerpt ngắn.',
    ): SeoArticle {
        $article = new SeoArticle;
        $article->forceFill(['title' => 'Balo chống gù cho bé', 'body' => $body, 'excerpt' => $excerpt, 'language' => 'vi']);
        $article->setRelation('site', null);
        $article->setRelation('faqs', new EloquentCollection);
        $metas = [new ArticleMeta(['meta_key' => 'seo_focus_keyword', 'meta_value' => 'balo chống gù'])];
        if ($meta !== '') {
            $metas[] = new ArticleMeta(['meta_key' => 'meta_description', 'meta_value' => $meta]);
        }
        $article->setRelation('articleMetas', new EloquentCollection($metas));

        return $article;
    }
}
