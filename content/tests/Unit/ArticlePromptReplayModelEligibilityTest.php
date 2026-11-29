<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use App\Models\ApiConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Services\ModelCapabilityRegistry;
use Omnichannel\Addons\AiPrompt\Models\SeoAiModel;
use Omnichannel\Addons\AiPrompt\Support\AiExecutionProfile;
use Omnichannel\Addons\Content\Services\ArticleAiHistory\ArticlePromptReplayService;
use Tests\TestCase;

final class ArticlePromptReplayModelEligibilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->timestamps();
        });
        Schema::create('api_connections', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->boolean('is_global')->default(false);
            $table->string('status')->default('active');
            $table->string('name');
            $table->string('provider');
            $table->text('api_key')->nullable();
            $table->timestamps();
        });
        Schema::create('seo_ai_models', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('api_connection_id');
            $table->string('status')->default('active');
            $table->string('display_name')->nullable();
            $table->string('raw_model_name');
            $table->json('capabilities')->nullable();
            $table->timestamps();
        });

        DB::table('users')->insert(['id' => 42, 'name' => 'Owner']);
        ApiConnection::query()->create([
            'id' => 7,
            'user_id' => 42,
            'is_global' => false,
            'status' => 'active',
            'name' => 'Legacy OpenRouter',
            'provider' => 'openrouter',
            'api_key' => 'test-key-usable-long-enough',
        ]);
    }

    protected function tearDown(): void
    {
        ModelCapabilityRegistry::flushRequestMemo();
        Schema::dropIfExists('seo_ai_models');
        Schema::dropIfExists('api_connections');
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    public function test_legacy_capability_metadata_is_resolved_by_registry_for_selector(): void
    {
        DB::table('seo_ai_models')->insert([
            'id' => 70,
            'api_connection_id' => 7,
            'status' => 'active',
            'display_name' => 'Legacy GPT',
            'raw_model_name' => 'openai/gpt-4o-mini',
            'capabilities' => json_encode([
                'source' => 'openrouter',
                'resolved' => ['text.generate', 'text.reasoning', 'structured_output'],
                'omi_areas' => [
                    'long_form_text' => ['source' => 'manual', 'enabled' => true, 'priority' => 100],
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        $selection = app(ArticlePromptReplayService::class)
            ->modelSelection(42, AiExecutionProfile::TextLongform);

        $model = SeoAiModel::query()->with('apiConnection')->findOrFail(70);
        self::assertContains(
            'text.generate',
            app(ModelCapabilityRegistry::class)->capabilitiesFor($model->apiConnection, $model->raw_model_name),
        );

        self::assertSame(1, $selection['counts']['accessible_active_connections']);
        self::assertSame(1, $selection['counts']['active_models']);
        self::assertSame(1, $selection['counts']['eligible_models']);
        self::assertSame(70, $selection['models'][0]['id']);
        self::assertNull($selection['message']);
    }

    public function test_selector_explains_when_registry_rejects_all_active_models(): void
    {
        DB::table('seo_ai_models')->insert([
            'id' => 71,
            'api_connection_id' => 7,
            'status' => 'active',
            'display_name' => 'Image only',
            'raw_model_name' => 'stability/stable-image-ultra',
            'capabilities' => json_encode(['source' => 'legacy', 'resolved' => ['image.generate']], JSON_THROW_ON_ERROR),
        ]);

        $selection = app(ArticlePromptReplayService::class)
            ->modelSelection(42, AiExecutionProfile::TextLongform);

        self::assertSame([], $selection['models']);
        self::assertSame(1, $selection['counts']['active_models']);
        self::assertSame(0, $selection['counts']['eligible_models']);
        self::assertStringContainsString('Không có model active', (string) $selection['message']);
    }

    public function test_selector_and_execution_share_the_same_eligibility_method(): void
    {
        $source = (string) file_get_contents((new \ReflectionClass(ArticlePromptReplayService::class))->getFileName());

        self::assertStringContainsString('freeModelsCandidates(', $source);
        self::assertStringContainsString('paidAreaCandidates(', $source);
        self::assertStringContainsString('eligibleExactCandidate(', $source);
        self::assertStringContainsString('$this->capabilities->satisfiesAll(', $source);
        self::assertStringNotContainsString("in_array('text.generate', \$capabilities", $source);
    }
}
