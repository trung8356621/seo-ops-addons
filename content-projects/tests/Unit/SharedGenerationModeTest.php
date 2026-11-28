<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\DataTransfer\AiRoutingContext;
use Omnichannel\Addons\AiPrompt\Services\AiRoutingContextResolver;
use Omnichannel\Addons\AiPrompt\Services\EffectiveAiCostPolicyResolver;
use Omnichannel\Addons\AiPrompt\Support\AiCostPolicy;
use Omnichannel\Addons\AiPrompt\Support\AiExecutionRoutingMode;
use Omnichannel\Addons\AiPrompt\Support\ArticleGenerationModePreference;
use Omnichannel\Addons\ContentProjects\Filament\Pages\GlobalMonthlyGeneratorPage;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource\Pages\ViewSeoProject;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource\Pages\ViewSeoProjectProgress;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectRun;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectProgressReadModel;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\GlobalMonthly\GlobalAutoGenerationPolicy;
use ReflectionClass;
use Tests\TestCase;

final class SharedGenerationModeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('user_meta');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_meta', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('meta_key');
            $table->text('meta_value')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('user_meta');
        Schema::dropIfExists('users');
        parent::tearDown();
    }

    public function test_default_is_auto_cost_and_user_scoped(): void
    {
        $u1 = User::query()->create(['name' => 'U1', 'email' => 'u1@example.test', 'password' => 'x']);
        $u2 = User::query()->create(['name' => 'U2', 'email' => 'u2@example.test', 'password' => 'x']);

        self::assertSame(
            ArticleGenerationModePreference::MODE_AUTO_COST,
            ArticleGenerationModePreference::modeForUserId((int) $u1->id),
        );

        ArticleGenerationModePreference::persistModeForUserId((int) $u1->id, ArticleGenerationModePreference::MODE_FREE_SPLIT);

        self::assertSame(
            ArticleGenerationModePreference::MODE_FREE_SPLIT,
            ArticleGenerationModePreference::modeForUserId((int) $u1->id),
        );
        self::assertSame(
            ArticleGenerationModePreference::MODE_AUTO_COST,
            ArticleGenerationModePreference::modeForUserId((int) $u2->id),
        );
    }

    public function test_monthly_and_content_projects_pages_sync_via_shared_user_preference(): void
    {
        $user = User::query()->create(['name' => 'Planner', 'email' => 'planner@example.test', 'password' => 'x']);
        $this->actingAs($user);

        // 1. Change on Monthly UI -> Content Projects UI reads the same mode
        $monthly = new GlobalMonthlyGeneratorPage;
        $monthly->aiCostPolicy = ArticleGenerationModePreference::MODE_PAID_SINGLE;
        $monthly->updatedAiCostPolicy();

        $progress = new ViewSeoProjectProgress;
        $syncProgress = (new ReflectionClass($progress))->getMethod('syncArticleGenerationModePreference');
        $syncProgress->setAccessible(true);
        $syncProgress->invoke($progress);
        self::assertSame(ArticleGenerationModePreference::MODE_PAID_SINGLE, $progress->articleGenerationMode);

        // 2. Change on Content Projects UI -> Monthly UI reads the same mode
        $viewProject = new ViewSeoProject;
        $viewProject->setArticleGenerationMode(ArticleGenerationModePreference::MODE_FREE_SPLIT);

        $monthlyReloaded = new GlobalMonthlyGeneratorPage;
        $monthlyReloaded->aiCostPolicy = ArticleGenerationModePreference::modeForUserId((int) $user->id);
        self::assertSame(ArticleGenerationModePreference::MODE_FREE_SPLIT, $monthlyReloaded->aiCostPolicy);
    }

    public function test_launch_settings_enforce_no_cross_fallback_and_do_not_mutate_inflight_jobs(): void
    {
        $user = User::query()->create(['name' => 'Writer', 'email' => 'writer@example.test', 'password' => 'x']);

        // Free Split -> FreeOnly, no Paid fallback
        ArticleGenerationModePreference::persistModeForUserId((int) $user->id, 'free_only');
        $freeSettings = ArticleGenerationModePreference::launchSettingsForUserId((int) $user->id);
        $effectiveFree = (new EffectiveAiCostPolicyResolver)->resolve(variables: $freeSettings);
        self::assertTrue($effectiveFree->isFreeOnly());
        self::assertSame(
            AiExecutionRoutingMode::FreeOnly,
            (new AiRoutingContextResolver)->resolveMode(new AiRoutingContext(
                costPolicy: $effectiveFree,
                freeOnly: true,
                itemGenerationMode: $freeSettings['_item_generation_mode'] ?? null,
            )),
        );

        // Snapshot into an in-flight job, then user flips preference to Paid Single
        $inFlightVars = $freeSettings;
        ArticleGenerationModePreference::persistModeForUserId((int) $user->id, 'default');

        // Stamping variables for the already-dispatched job must preserve Free Split
        $stamped = ArticleGenerationModePreference::stampIntoVariables($inFlightVars, (int) $user->id);
        self::assertSame('free_only', $stamped[AiCostPolicy::SETTING_KEY]);

        // New job dispatched after flip uses Paid Single (PaidPreferred + paid_only)
        $paidSettings = ArticleGenerationModePreference::launchSettingsForUserId((int) $user->id);
        $effectivePaid = (new EffectiveAiCostPolicyResolver)->resolve(variables: $paidSettings);
        self::assertFalse($effectivePaid->isFreeOnly());
        self::assertTrue((new GlobalAutoGenerationPolicy)->settingsEnforcePaidOnly($paidSettings));
        self::assertSame(
            AiExecutionRoutingMode::PaidPreferred,
            (new AiRoutingContextResolver)->resolveMode(new AiRoutingContext(
                costPolicy: $effectivePaid,
                freeOnly: false,
                itemGenerationMode: $paidSettings['_item_generation_mode'] ?? null,
            )),
        );
    }

    public function test_auto_cost_snapshot_remains_free_first_with_paid_fallback(): void
    {
        $user = User::query()->create(['name' => 'Auto', 'email' => 'auto@example.test', 'password' => 'x']);
        ArticleGenerationModePreference::persistModeForUserId((int) $user->id, 'auto_cost');

        $settings = ArticleGenerationModePreference::launchSettingsForUserId((int) $user->id);

        self::assertSame('auto_cost', $settings[AiCostPolicy::SETTING_KEY]);
        self::assertSame('auto_cost', $settings['ai_generation_mode']);
        self::assertArrayNotHasKey('_item_generation_mode', $settings);
        self::assertSame(
            AiExecutionRoutingMode::FreeFirstWithPaidFallback,
            (new AiRoutingContextResolver)->resolveMode(new AiRoutingContext(
                costPolicy: (new EffectiveAiCostPolicyResolver)->resolve(variables: $settings),
                itemGenerationMode: $settings['_item_generation_mode'] ?? null,
            )),
        );
    }

    public function test_progress_read_model_displays_accurate_labels_for_all_three_modes(): void
    {
        $readModel = (new ReflectionClass(ContentProjectProgressReadModel::class))->newInstanceWithoutConstructor();
        $method = (new ReflectionClass(ContentProjectProgressReadModel::class))->getMethod('resolveRunAiMode');
        $method->setAccessible(true);

        $runAuto = new SeoProjectRun(['settings' => ['ai_cost_policy' => 'auto_cost']]);
        self::assertSame(['policy' => 'auto_cost', 'label' => 'Auto Cost'], $method->invoke($readModel, $runAuto));

        $runFree = new SeoProjectRun(['settings' => ['ai_cost_policy' => 'free_only']]);
        self::assertSame(['policy' => 'free_only', 'label' => 'Free Split'], $method->invoke($readModel, $runFree));

        $runPaid = new SeoProjectRun(['settings' => ['ai_cost_policy' => 'default']]);
        self::assertSame(['policy' => 'default', 'label' => 'Paid Single'], $method->invoke($readModel, $runPaid));
    }
}
