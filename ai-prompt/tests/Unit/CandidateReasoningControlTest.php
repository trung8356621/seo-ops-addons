<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use App\Models\ApiConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\DataTransfer\RoutedAiCandidate;
use Omnichannel\Addons\AiPrompt\Models\SeoAiModel;
use Omnichannel\Addons\AiPrompt\Support\CandidateReasoningControl;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairModelGateway;
use Tests\TestCase;

/**
 * Opt-in reasoning control: applied only to candidates whose provider catalog supports
 * `reasoning` and whose client forwards it; absent option = byte-identical behaviour.
 */
final class CandidateReasoningControlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $schema = Schema::connection((new SeoAiModel())->getConnectionName());
        $schema->dropIfExists('seo_ai_models');
        $schema->create('seo_ai_models', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('api_connection_id')->nullable();
            $t->string('category')->nullable();
            $t->string('raw_model_name');
            $t->string('display_name')->nullable();
            $t->json('capabilities')->nullable();
            $t->timestamps();
        });
        $this->model(11, 'nvidia/nemotron-3.5-lightning:free', ['include_reasoning', 'max_tokens', 'reasoning', 'seed']);
        $this->model(12, 'some/plain-model:free', ['max_tokens', 'temperature']);
        $this->model(13, 'claude-sonnet', ['reasoning']);
    }

    public function test_supported_candidate_gets_low_reasoning_effort(): void
    {
        $result = (new CandidateReasoningControl())->apply(
            ['max_output' => 3967, CandidateReasoningControl::OPTION => ['effort' => 'low']],
            [CandidateReasoningControl::OPTION => ['effort' => 'low']],
            $this->candidate('openrouter', 'nvidia/nemotron-3.5-lightning:free', 11),
        );

        self::assertSame('applied', $result['status']);
        self::assertSame(['effort' => 'low'], $result['options']['reasoning']);
        self::assertSame(3967, $result['options']['max_output'], 'output budget untouched');
        self::assertArrayNotHasKey(CandidateReasoningControl::OPTION, $result['options'], 'internal option never reaches the provider');
    }

    public function test_unsupported_or_unknown_candidates_get_no_reasoning_parameter(): void
    {
        $control = new CandidateReasoningControl();
        $request = [CandidateReasoningControl::OPTION => ['effort' => 'low']];
        $call = ['max_output' => 3967, CandidateReasoningControl::OPTION => ['effort' => 'low']];

        foreach ([
            'catalog lacks reasoning' => $this->candidate('openrouter', 'some/plain-model:free', 12),
            'no catalog row' => $this->candidate('openrouter', 'unknown/model:free', null),
            'client never forwards reasoning' => $this->candidate('claude', 'claude-sonnet', 13),
        ] as $case => $candidate) {
            $result = $control->apply($call, $request, $candidate);
            self::assertSame('unsupported', $result['status'], $case);
            self::assertSame(['max_output' => 3967], $result['options'], $case.': request identical to no option');
        }
    }

    public function test_hooks_without_the_option_are_unaffected(): void
    {
        $call = ['max_output' => 2048, 'reasoning' => ['effort' => 'high'], 'temperature' => 0.2];
        $result = (new CandidateReasoningControl())->apply($call, [], $this->candidate('openrouter', 'nvidia/nemotron-3.5-lightning:free', 11));

        self::assertSame('not_requested', $result['status']);
        self::assertSame($call, $result['options'], 'existing per-target options (incl. reasoning) are left as configured');

        $executor = (string) file_get_contents(dirname(__DIR__, 2).'/src/Services/CanonicalAiTextExecutionService.php');
        self::assertStringContainsString('if (array_key_exists(CandidateReasoningControl::OPTION, $options))', $executor, 'executor applies it only when requested');
        self::assertStringContainsString(": 2048));", $executor, 'global default ceiling unchanged');
    }

    public function test_disabled_reasoning_reaches_only_compatible_candidates(): void
    {
        $control = new CandidateReasoningControl();
        $request = [CandidateReasoningControl::OPTION => ['enabled' => false]];
        $call = ['max_output' => 4854, CandidateReasoningControl::OPTION => ['enabled' => false]];

        $supported = $control->apply($call, $request, $this->candidate('openrouter', 'nvidia/nemotron-3.5-lightning:free', 11));
        self::assertSame('applied', $supported['status']);
        self::assertSame(['max_output' => 4854, 'reasoning' => ['enabled' => false]], $supported['options']);

        foreach ([
            $this->candidate('openrouter', 'some/plain-model:free', 12),
            $this->candidate('claude', 'claude-sonnet', 13),
        ] as $candidate) {
            $result = $control->apply($call, $request, $candidate);
            self::assertSame('unsupported', $result['status']);
            self::assertSame(['max_output' => 4854], $result['options']);
        }
    }

    public function test_blr_gateway_disables_reasoning_and_keeps_its_budget(): void
    {
        $gateway = (new \ReflectionClass(LanguageRepairModelGateway::class))->newInstanceWithoutConstructor();
        $options = $gateway->requestOptions(3967, 5727);

        self::assertSame(['enabled' => false], $options[CandidateReasoningControl::OPTION]);
        self::assertSame(3967, $options['max_output']);
        self::assertSame(5727, $options['prompt_result_id']);
        self::assertArrayNotHasKey('reasoning', $options, 'never sent blindly to every candidate');

        config()->set('language-repair.candidate_reasoning', []);
        self::assertArrayNotHasKey(CandidateReasoningControl::OPTION, $gateway->requestOptions(3967, null));
    }

    /** @param list<string> $supported */
    private function model(int $id, string $name, array $supported): void
    {
        DB::connection((new SeoAiModel())->getConnectionName())->table('seo_ai_models')->insert([
            'id' => $id,
            'api_connection_id' => 2,
            'raw_model_name' => $name,
            'capabilities' => json_encode(['provider_metadata' => ['supported_parameters' => $supported]]),
        ]);
    }

    private function candidate(string $provider, string $model, ?int $seoAiModelId): RoutedAiCandidate
    {
        $connection = new ApiConnection();
        $connection->forceFill(['id' => 2, 'provider' => $provider]);

        return new RoutedAiCandidate(
            profile: 'text.fast',
            connection: $connection,
            provider: $provider,
            model: $model,
            capabilities: [],
            priority: 1,
            seoAiModelId: $seoAiModelId,
            isFree: true,
        );
    }
}
