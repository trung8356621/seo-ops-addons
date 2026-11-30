<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\AiPrompt\Exceptions\PromptRunException;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookExecutionInput;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentAutoDnaPolicy;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentSuggestionPlannerService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\PlanningDiscoveryPromptExecutor;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\PlanningPromptTransport;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Golden regression for the shared executor extracted from NewContentSuggestionPlannerService:
 * Prompt Management variables, hook envelope, repair call and PromptResult accounting must be
 * byte-identical to the pre-extraction planner (Idea Generation behaviour unchanged).
 */
final class PlanningDiscoveryPromptExecutorGoldenTest extends TestCase
{
    private const VALID = '[{"keyword":"balo du lich","suggested_title":"Balo du lịch nhẹ","description":"Brief.","suggestion_reason":"gap","source_signal":"keyword_gap","cluster_ref":"manual:abc","dna_phrases":["nhẹ"]}]';

    public function test_create_discovery_sends_golden_variables_and_envelope_in_one_call(): void
    {
        $transport = $this->transport([['value' => self::VALID, 'prompt_result_id' => 4995]]);
        $planner = $this->planner($transport);

        $noteItems = [[
            'cluster_ref' => 'manual:abc',
            'source_type' => 'manual_seed',
            'seed_text' => 'balo du lịch',
            'cluster_name_snapshot' => 'balo du lịch',
            'target_dna_count' => 1,
            'dna' => [],
        ]];

        $out = $this->discoverOnce($planner, [
            'seedTopic' => 'example.com',
            'count' => 5,
            'brief' => "BRIEF\nSYSTEM AUTOMATION POLICY (cross_batch_continuation v1):\n- x",
            'primaryLanguage' => 'vi',
            'contentType' => 'post',
            'actorId' => 9,
            'siteId' => 3,
            'notes' => '  note  ',
            'noteItems' => $noteItems,
        ]);

        self::assertCount(1, $transport->calls);
        $call = $transport->calls[0];
        self::assertSame('keyword.discovery.structured', $call['hook']);
        self::assertSame('0.1.0', $call['version']);

        $meta = (new NewContentAutoDnaPolicy)->metadata(5, $noteItems);
        $brief = "BRIEF\nSYSTEM AUTOMATION POLICY (cross_batch_continuation v1):\n- x";
        // Golden = exact legacy $legacyVariables of the pre-extraction discoverOnce().
        self::assertSame([
            'seed_topic' => 'example.com',
            'count' => '5',
            'keyword_count' => '5',
            'requested_quantity' => '5',
            'brief' => $brief,
            'user_brief' => $brief,
            'planning_context' => $brief,
            'notes' => 'note',
            'primary_language' => 'vi',
            'post_type' => 'post',
            'content_type' => 'post',
            '_automation_policy' => json_encode($meta, JSON_UNESCAPED_UNICODE),
            '_auto_dna_version' => (string) NewContentAutoDnaPolicy::VERSION,
        ], $call['variables']);

        /** @var PromptHookExecutionInput $env */
        $env = $call['envelope'];
        self::assertSame(['site_id' => 3, 'actor_id' => 9, 'locale' => 'vi', 'site_locale' => 'vi'], $env->context);
        self::assertSame([
            'seed_topic' => 'example.com',
            'count' => 5,
            'brief' => $brief,
            'primary_language' => 'vi',
            'post_type' => 'post',
            'content_type' => 'post',
        ], $env->input);
        self::assertSame(['automation_policy' => $meta], $env->settings);

        self::assertSame(4995, $out['prompt_result_id']);
        self::assertSame([4995], $out['prompt_result_ids']);
        self::assertSame(1, $planner->logicalDiscoveryCallCount());
    }

    public function test_invalid_first_output_triggers_one_schema_repair_keeping_continuation(): void
    {
        $transport = $this->transport([
            ['value' => '[{"foo": "this payload has no importable keyword or title fields at all"}]', 'prompt_result_id' => 11],
            ['value' => self::VALID, 'prompt_result_id' => 12],
        ]);
        $planner = $this->planner($transport);
        $brief = "BRIEF\nSYSTEM AUTOMATION POLICY (cross_batch_continuation v1):\n- Already accepted compact intents:\n- a | b";

        $out = $this->discoverOnce($planner, [
            'seedTopic' => 'example.com',
            'count' => 3,
            'brief' => $brief,
            'primaryLanguage' => 'vi',
            'contentType' => 'post',
            'actorId' => null,
            'siteId' => 0,
            'notes' => '',
            'noteItems' => [],
        ]);

        self::assertCount(2, $transport->calls);
        $repair = $transport->calls[1]['variables'];
        self::assertSame(PlanningDiscoveryPromptExecutor::REPAIR_NOTES, $repair['notes']);
        self::assertStringStartsWith('REPAIR TASK — FORMAT ONLY', $repair['brief']);
        self::assertStringContainsString('cross_batch_continuation', $repair['brief']);
        self::assertSame($repair['brief'], $repair['user_brief']);
        self::assertSame($repair['brief'], $repair['planning_context']);
        self::assertArrayNotHasKey('_automation_policy', $repair);
        self::assertSame(['locale' => 'vi', 'site_locale' => 'vi'], $transport->calls[1]['envelope']->context);

        self::assertSame(12, $out['prompt_result_id']);
        self::assertSame([11, 12], $out['prompt_result_ids']);
        self::assertSame(2, $planner->logicalDiscoveryCallCount());
    }

    public function test_failed_provider_call_keeps_prompt_result_id_for_batch_history(): void
    {
        $transport = $this->transport([new PromptRunException('provider boom', 0, null, ['prompt_result_id' => 77])]);
        $executor = new PlanningDiscoveryPromptExecutor($transport);

        try {
            $executor->execute(['seed_topic' => 'x'], 'x', 2, 'b', 'vi', 'post', null, 1);
            self::fail('expected exception');
        } catch (PromptRunException) {
        }

        self::assertSame([77], $executor->lastPromptResultIds());
        self::assertFalse($executor->lastPromptResultIdWasSet(), 'Legacy "last id" is decided by the planner from the exception.');
        self::assertSame(1, $executor->lastLogicalCalls());
    }

    public function test_rewrite_repair_brief_requires_exactly_one_result_per_ref(): void
    {
        $transport = $this->transport([
            ['value' => '[{"foo": "this payload has no importable keyword or title fields at all"}]', 'prompt_result_id' => 1],
            ['value' => self::VALID, 'prompt_result_id' => 2],
        ]);
        $executor = new PlanningDiscoveryPromptExecutor($transport);
        $executor->execute(['seed_topic' => 'x'], 'x', 2, 'b', 'vi', 'post', null, 1, [], ['article:1', 'article:2'], exactlyOnePerRef: true);

        self::assertStringContainsString('EXACTLY ONE RESULT PER cluster_ref: return exactly 2 objects', $transport->calls[1]['variables']['brief']);
    }

    /**
     * @param  list<array{value: mixed, prompt_result_id: int|null}|\Throwable>  $responses
     */
    private function transport(array $responses): PlanningPromptTransport
    {
        return new class($responses) implements PlanningPromptTransport
        {
            /** @var list<array<string, mixed>> */
            public array $calls = [];

            public function __construct(private array $responses) {}

            public function run(string $hookKey, string $version, array $legacyVariables, PromptHookExecutionInput $envelope): array
            {
                $this->calls[] = ['hook' => $hookKey, 'version' => $version, 'variables' => $legacyVariables, 'envelope' => $envelope];
                $next = array_shift($this->responses);
                if ($next instanceof \Throwable) {
                    throw $next;
                }

                return $next;
            }
        };
    }

    private function planner(PlanningPromptTransport $transport): NewContentSuggestionPlannerService
    {
        $planner = (new ReflectionClass(NewContentSuggestionPlannerService::class))->newInstanceWithoutConstructor();
        $set = function (string $prop, mixed $value): void {
            $this->{$prop} = $value;
        };
        \Closure::bind($set, $planner, NewContentSuggestionPlannerService::class)('discoveryExecutor', new PlanningDiscoveryPromptExecutor($transport));
        \Closure::bind($set, $planner, NewContentSuggestionPlannerService::class)('logicalDiscoveryCalls', 0);
        \Closure::bind($set, $planner, NewContentSuggestionPlannerService::class)('lastDiscoveryPromptResultId', null);
        \Closure::bind($set, $planner, NewContentSuggestionPlannerService::class)('lastDiscoveryPromptResultIds', []);

        return $planner;
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function discoverOnce(NewContentSuggestionPlannerService $planner, array $args): array
    {
        $m = new \ReflectionMethod(NewContentSuggestionPlannerService::class, 'discoverOnce');

        return $m->invoke($planner, ...$args);
    }
}
