<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\DataTransfer\ModelContextCapability;
use Omnichannel\Addons\AiPrompt\PromptBudget\PromptSplitStrategyRegistry;
use Omnichannel\Addons\AiPrompt\Services\ArticleFaqPromptVariablesService;
use Omnichannel\Addons\AiPrompt\Services\PromptBudgetPreflightService;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Omnichannel\Addons\AiPrompt\Services\PromptTokenEstimator;
use Omnichannel\Addons\AiPrompt\Support\FaqPromptSource;
use Omnichannel\Addons\Content\Models\ArticleMeta;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleFaqGeneratorService;
use Tests\TestCase;

/**
 * Internal FAQ Generate requests a 2048-token output ceiling (reasoning + JSON) for Free reasoning
 * models. The registry reserve of article.faq.generate stays 800 for every other caller.
 */
final class ArticleFaqInternalOutputBudgetTest extends TestCase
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

    public function test_only_internal_generate_variables_carry_the_output_budget(): void
    {
        $generator = $this->generator();
        $article = $this->article();

        self::assertSame(2048, $generator->buildInternalPromptVariables($article)[FaqPromptSource::OUTPUT_TOKENS_VARIABLE]);
        self::assertArrayNotHasKey(FaqPromptSource::OUTPUT_TOKENS_VARIABLE, $generator->buildPromptVariables($article), 'Native Agent');
        self::assertArrayNotHasKey(FaqPromptSource::OUTPUT_TOKENS_VARIABLE, app(ArticleFaqPromptVariablesService::class)->buildForFaqGeneration($article, [
            'mode' => 'renew', 'faq_question' => 'Q?', 'faq_answer' => 'A.',
        ]), 'Renew');
    }

    public function test_budget_variable_does_not_reach_the_compiled_prompt(): void
    {
        $vars = $this->generator()->buildInternalPromptVariables($this->article());
        $runner = app(PromptRunnerService::class);
        $prompt = (new \Omnichannel\Addons\AiPrompt\Models\SeoPrompt)->forceFill([
            'id' => 6, 'name' => 'Tạo FAQ', 'hook_key' => 'article.faq.generate', 'tools' => 'default',
            'markdown_content' => (string) file_get_contents(dirname(__DIR__).'/Fixtures/faq/prompt6_production.md'),
        ]);
        $without = $vars;
        unset($without[FaqPromptSource::OUTPUT_TOKENS_VARIABLE]);

        self::assertSame($runner->compileForExecution($prompt, $without), $runner->compileForExecution($prompt, $vars));
    }

    public function test_faq_reserve_is_800_by_default_and_2048_when_requested(): void
    {
        $capability = new ModelContextCapability(
            contextWindow: 262_144,
            maxOutputTokens: 8192,
            capabilitySource: 'test',
            estimatorFamily: PromptTokenEstimator::FAMILY_DEFAULT,
            isReasoningModel: true,
            safetyMarginTokens: 800,
        );
        $strategy = (new PromptSplitStrategyRegistry)->forHook('article.faq.generate');

        self::assertSame(800, $strategy->estimateOutputReserve([], $capability), 'registry default unchanged');
        self::assertSame(800, $strategy->estimateOutputReserve(['requested_output_tokens' => 0], $capability));
        self::assertSame(2048, $strategy->estimateOutputReserve(['requested_output_tokens' => 2048], $capability));

        $plan = (new PromptBudgetPreflightService)->planWithCapability($capability, $strategy, 'short FAQ prompt', [
            'desired_output_tokens' => 2048,
            'minimum_required_output_tokens' => 716,
        ]);
        self::assertSame(2048, $plan->requestedMaxOutputTokens, 'provider max_tokens');
    }

    public function test_runner_honors_the_variable_for_the_faq_hook_only(): void
    {
        $src = (string) file_get_contents((string) (new \ReflectionClass(PromptRunnerService::class))->getFileName());
        self::assertStringContainsString(
            "'requested_output_tokens' => \$hookKey === 'article.faq.generate'\n"
            ."                ? (int) (\$routeVariables[\\Omnichannel\\Addons\\AiPrompt\\Support\\FaqPromptSource::OUTPUT_TOKENS_VARIABLE] ?? 0)\n"
            .'                : 0,',
            str_replace("\r\n", "\n", $src),
        );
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

    private function article(): SeoArticle
    {
        $article = (new SeoArticle)->forceFill(['title' => 'Balo chống gù cho bé', 'body' => '<p>Body</p>', 'excerpt' => '', 'language' => 'vi']);
        $article->setRelation('site', null);
        $article->setRelation('faqs', new EloquentCollection);
        $article->setRelation('articleMetas', new EloquentCollection([
            new ArticleMeta(['meta_key' => 'meta_description', 'meta_value' => 'Cách chọn balo chống gù cho bé.']),
        ]));

        return $article;
    }
}
