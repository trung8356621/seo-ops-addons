<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\Services\ArticleFaqPromptVariablesService;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Omnichannel\Addons\Content\Models\ArticleMeta;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleFaqGeneratorService;
use Tests\TestCase;

/**
 * Native / External Agent FAQ compile (ExternalAgentSpecializedFeatureService::compileFaq →
 * ArticleFaqGeneratorService::buildPromptVariables → PromptRunnerService::compileForExecution) must stay
 * byte-identical to HEAD 534c692a with the production Prompt #6 (sha 6a9cfc33…). The golden file was
 * written by this test at HEAD (FAQ_GOLDEN_WRITE=1) before the internal Compact Input change.
 */
final class ArticleFaqNativeAgentGoldenTest extends TestCase
{
    private const PROMPT6_SHA256 = '6a9cfc33883981ddff4d6a3645f161ff0bac2e4fb02d6efd91370e5b0d609013';

    protected function setUp(): void
    {
        parent::setUp();
        // Settings store (SeoPromptSettingsService) empty: default tone / settings, deterministic.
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

    public function test_native_agent_compiled_faq_prompt_matches_head_byte_for_byte(): void
    {
        $markdown = (string) file_get_contents(self::fixture('prompt6_production.md'));
        self::assertSame(self::PROMPT6_SHA256, hash('sha256', $markdown), 'Prompt #6 fixture = production Prompt #6 (fingerprint input)');

        $prompt = new SeoPrompt;
        $prompt->forceFill(['id' => 6, 'name' => 'Tạo FAQ', 'markdown_content' => $markdown, 'hook_key' => 'article.faq.generate', 'tools' => 'default']);

        $variables = $this->generator()->buildPromptVariables(self::transientArticle(), ['tone' => 'Giáo dục, hướng dẫn', 'keyword' => 'balo laptop chống nước']);
        $compiled = app(PromptRunnerService::class)->compileForExecution($prompt, $variables);

        $golden = self::fixture('native_agent_compiled_faq_head.txt');
        if (getenv('FAQ_GOLDEN_WRITE') === '1') {
            file_put_contents($golden, $compiled);
        }

        self::assertFileExists($golden);
        self::assertSame((string) file_get_contents($golden), $compiled);
        self::assertStringContainsString('[START_ARTICLE_CONTENT]', $compiled, 'Native keeps the article body');
        self::assertStringContainsString('lớp vải phủ PU', $compiled, 'Native keeps the body after the Featured Snippet');
    }

    public function test_faq_renew_variables_match_head_byte_for_byte(): void
    {
        $article = self::transientArticle();
        $variables = app(ArticleFaqPromptVariablesService::class)->buildForFaqGeneration($article, [
            'mode' => 'renew',
            'faq_question' => 'Vải 600D có chống nước không?',
            'faq_answer' => 'Vải 600D phủ PU chống nước tốt.',
            'existing_faqs' => 'Q: Nên chọn balo bao nhiêu lít?',
        ]);
        ksort($variables);
        $encoded = (string) json_encode($variables, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        $golden = self::fixture('renew_variables_head.json');
        if (getenv('FAQ_GOLDEN_WRITE') === '1') {
            file_put_contents($golden, $encoded);
        }

        self::assertFileExists($golden);
        self::assertSame((string) file_get_contents($golden), $encoded);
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

    /** Same shape as ExternalAgentSpecializedFeatureService::transientArticle() + bodyWithSnippet(). */
    private static function transientArticle(): SeoArticle
    {
        $article = (new SeoArticle)->forceFill([
            'site_id' => 0,
            'title' => 'Balo laptop chống nước tốt nhất',
            'status' => 'draft',
            'language' => 'vi',
            'body' => '<p>Mở bài về balo laptop.</p>'
                .'<section data-omi-featured-snippet="phase2"><p><strong>Balo laptop chống nước</strong> là balo có lớp vải phủ PU giúp bảo vệ laptop.</p></section>'
                .'<h2>Chất liệu</h2><p>Vải 600D phủ PU.</p><ul><li>Khóa chống nước</li><li>Đáy cao su</li></ul>'
                .'<h2>Câu hỏi thường gặp</h2><p class="omi-faq-placeholder" data-omi-faq="1">[omi_faq]</p>'
                .'<h2>Kết luận</h2><p>Chọn đúng nhu cầu.</p>',
        ]);
        $article->setRelation('articleMetas', new EloquentCollection([
            new ArticleMeta(['meta_key' => 'seo_focus_keyword', 'meta_value' => 'balo laptop chống nước']),
            new ArticleMeta(['meta_key' => 'seo_meta_description', 'meta_value' => 'Meta không được dùng cho FAQ của Native Agent.']),
        ]));
        $article->setRelation('faqs', new EloquentCollection);
        $article->setRelation('site', null);

        return $article;
    }

    private static function fixture(string $name): string
    {
        return dirname(__DIR__).'/Fixtures/faq/'.$name;
    }
}
