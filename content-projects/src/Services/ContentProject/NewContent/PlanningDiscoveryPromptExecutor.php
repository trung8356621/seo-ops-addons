<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent;

use Omnichannel\Addons\AiPrompt\Exceptions\PromptRunException;
use Omnichannel\Addons\AiPrompt\PromptHooks\Exceptions\PromptHookFailure;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookExecutionInput;
use InvalidArgumentException;
use Throwable;

/**
 * Shared Planning prompt executor (Idea Generation Create + SEO Audit Rewrite brief).
 *
 * Extracted from NewContentSuggestionPlannerService::discoverOnce / runDiscoveryPrompt /
 * acceptStructuredDiscoveryValue with identical behaviour:
 * - one call through {@see PlanningPromptTransport} (Prompt #25 via Settings binding, routing, failover);
 * - decode + importer-schema gate ({@see NewContentSuggestionStructuredResult}, {@see NewContentSuggestionParser});
 * - at most one schema-only repair call (keeps cross-batch continuation block).
 *
 * Input building, orchestration, dedup and persistence stay with each caller.
 * Every physical call's PromptResult id is reported so callers can store it per batch.
 */
final class PlanningDiscoveryPromptExecutor
{
    public const HOOK_KEY = 'keyword.discovery.structured';

    public const HOOK_VERSION = '0.1.0';

    public const REPAIR_NOTES = 'REPAIR: return JSON only. Do not add new suggestions.';

    private int $lastLogicalCalls = 0;

    private bool $lastPromptResultIdSet = false;

    private ?int $lastPromptResultId = null;

    /** @var list<int> */
    private array $lastPromptResultIds = [];

    private readonly PlanningPromptTransport $transport;

    /**
     * Transport defaults to the production bridge (container-built) so no service-provider binding is needed.
     */
    public function __construct(
        ?PlanningPromptTransport $transport = null,
        private readonly NewContentSuggestionParser $parser = new NewContentSuggestionParser,
    ) {
        $this->transport = $transport ?? app(BridgePlanningPromptTransport::class);
    }

    /**
     * @param  array<string, mixed>  $legacyVariables  Prompt Management variables (caller-built).
     * @param  array<string, mixed>  $automationPolicyMeta  Hook envelope settings.automation_policy.
     * @param  list<string>  $allowedClusterRefs  Attribution refs (repair brief keeps them).
     * @return array{value: mixed, prompt_result_id: int|null, prompt_result_ids: list<int>, logical_calls: int}
     */
    public function execute(
        array $legacyVariables,
        string $seedTopic,
        int $count,
        string $brief,
        string $primaryLanguage,
        string $contentType,
        ?int $actorId,
        int $siteId,
        array $automationPolicyMeta = [],
        array $allowedClusterRefs = [],
        string $hookKey = self::HOOK_KEY,
        string $hookVersion = self::HOOK_VERSION,
        bool $exactlyOnePerRef = false,
    ): array {
        $this->lastLogicalCalls = 0;
        $this->lastPromptResultIdSet = false;
        $this->lastPromptResultId = null;
        $this->lastPromptResultIds = [];

        $count = max(1, $count);
        $this->lastLogicalCalls++;

        $first = $this->call(
            $hookKey,
            $hookVersion,
            $legacyVariables,
            $seedTopic,
            $count,
            $brief,
            $primaryLanguage,
            $contentType,
            $actorId,
            $siteId,
            $automationPolicyMeta,
        );

        $accepted = $this->acceptStructuredValue($first['value'], $count);
        if ($accepted !== null) {
            $this->setLastPromptResultId($first['prompt_result_id']);

            return $this->result($accepted, $first['prompt_result_id']);
        }

        $firstDecoded = NewContentSuggestionStructuredResult::decode($first['value']);
        // Truncated / incomplete JSON — do not import; repair only when enough text exists.
        if (($firstDecoded['code'] ?? '') === NewContentSuggestionStructuredResult::CODE_INCOMPLETE
            && mb_strlen(trim(is_string($first['value']) ? $first['value'] : (string) json_encode($first['value']))) < 40
        ) {
            throw new InvalidArgumentException(
                'Planner structured output incomplete (truncated). '.((string) ($firstDecoded['error'] ?? '')),
            );
        }

        $this->lastLogicalCalls++;
        $invalidRaw = is_string($first['value'])
            ? $first['value']
            : (string) json_encode($first['value'], JSON_UNESCAPED_UNICODE);
        $repairBrief = NewContentSuggestionStructuredResult::repairBrief(
            $invalidRaw,
            $contentType,
            $count,
            $allowedClusterRefs,
            $exactlyOnePerRef,
        );
        // Preserve cross-batch exclusions — repair previously wiped continuation (run20 PR1117).
        $continuationBlock = NewContentCrossBatchContinuationPolicy::extractBlockFromBrief($brief);
        if ($continuationBlock !== '') {
            $repairBrief = rtrim($repairBrief)."\n\n".$continuationBlock;
        }
        $repairVariables = $legacyVariables;
        $repairVariables['brief'] = $repairBrief;
        $repairVariables['user_brief'] = $repairBrief;
        $repairVariables['planning_context'] = $repairBrief;
        $repairVariables['notes'] = self::REPAIR_NOTES;

        $second = $this->call(
            $hookKey,
            $hookVersion,
            $repairVariables,
            $seedTopic,
            $count,
            $repairBrief,
            $primaryLanguage,
            $contentType,
            $actorId,
            $siteId,
            $automationPolicyMeta,
        );

        $repairedAccepted = $this->acceptStructuredValue($second['value'], $count);
        if ($repairedAccepted === null) {
            $repaired = NewContentSuggestionStructuredResult::decode($second['value']);
            $this->setLastPromptResultId($second['prompt_result_id'] ?? $first['prompt_result_id']);
            throw new InvalidArgumentException(
                'Planner structured output invalid after repair ('.(string) ($repaired['code'] ?? 'invalid').'): '
                .(string) ($repaired['error'] ?? 'decode failed'),
            );
        }

        $this->setLastPromptResultId($second['prompt_result_id'] ?? $first['prompt_result_id']);

        return $this->result($repairedAccepted, $second['prompt_result_id'] ?? $first['prompt_result_id']);
    }

    /**
     * Decode + importer-schema gate. Returns decoded value or null when repair is warranted.
     */
    public function acceptStructuredValue(mixed $raw, int $requested): mixed
    {
        $decoded = NewContentSuggestionStructuredResult::decode($raw);
        if (! $decoded['ok']) {
            return null;
        }

        $value = $decoded['value'];
        $parsed = $this->parser->parse($value, $requested);
        if (count($parsed['candidates']) > 0) {
            return $value;
        }

        // Valid empty array / empty envelope — not a schema failure.
        if ((int) $parsed['generated'] === 0) {
            return $value;
        }

        // Non-empty payload but zero importable rows → repair formatting once.
        return null;
    }

    /** Logical calls (first + repair) of the most recent execute(), including failed ones. */
    public function lastLogicalCalls(): int
    {
        return $this->lastLogicalCalls;
    }

    /** True when the most recent execute() decided a "last PromptResult" (legacy planner semantics). */
    public function lastPromptResultIdWasSet(): bool
    {
        return $this->lastPromptResultIdSet;
    }

    public function lastPromptResultId(): ?int
    {
        return $this->lastPromptResultId;
    }

    /**
     * Every PromptResult id produced by the most recent execute() (first, repair, failed calls when known).
     *
     * @return list<int>
     */
    public function lastPromptResultIds(): array
    {
        return $this->lastPromptResultIds;
    }

    /**
     * @param  array<string, mixed>  $legacyVariables
     * @param  array<string, mixed>  $automationPolicyMeta
     * @return array{value: mixed, prompt_result_id: int|null}
     */
    private function call(
        string $hookKey,
        string $hookVersion,
        array $legacyVariables,
        string $seedTopic,
        int $count,
        string $brief,
        string $primaryLanguage,
        string $contentType,
        ?int $actorId,
        int $siteId,
        array $automationPolicyMeta,
    ): array {
        $envelope = self::buildEnvelope(
            $seedTopic,
            $count,
            $brief,
            $primaryLanguage,
            $contentType,
            $actorId,
            $siteId,
            $automationPolicyMeta,
        );

        try {
            $response = $this->transport->run($hookKey, $hookVersion, $legacyVariables, $envelope);
        } catch (Throwable $e) {
            $failedId = self::promptResultIdFromThrowable($e);
            if ($failedId !== null) {
                $this->rememberPromptResultId($failedId);
            }
            throw $e;
        }

        $id = $response['prompt_result_id'] ?? null;
        $id = is_int($id) && $id > 0 ? $id : null;
        if ($id !== null) {
            $this->rememberPromptResultId($id);
        }

        return [
            'value' => $response['value'] ?? null,
            'prompt_result_id' => $id,
        ];
    }

    /**
     * Hook envelope (manifest input_schema) — identical to the pre-extraction planner.
     *
     * @param  array<string, mixed>  $automationPolicyMeta
     */
    public static function buildEnvelope(
        string $seedTopic,
        int $count,
        string $brief,
        string $primaryLanguage,
        string $contentType,
        ?int $actorId,
        int $siteId,
        array $automationPolicyMeta = [],
    ): PromptHookExecutionInput {
        $context = array_filter([
            'site_id' => $siteId > 0 ? $siteId : null,
            'actor_id' => $actorId !== null && $actorId > 0 ? $actorId : null,
            'locale' => $primaryLanguage,
            'site_locale' => $primaryLanguage,
        ], static fn (mixed $v): bool => $v !== null);

        $settings = [];
        if ($automationPolicyMeta !== []) {
            $settings['automation_policy'] = $automationPolicyMeta;
        }

        return PromptHookExecutionInput::fromArray([
            'context' => $context,
            'input' => [
                'seed_topic' => $seedTopic,
                'count' => max(1, $count),
                'brief' => $brief,
                'primary_language' => $primaryLanguage,
                'post_type' => $contentType,
                'content_type' => $contentType,
            ],
            'previous_outputs' => [],
            'settings' => $settings,
        ]);
    }

    public static function promptResultIdFromThrowable(Throwable $e): ?int
    {
        if ($e instanceof PromptRunException) {
            $fromContext = (int) ($e->context['prompt_result_id'] ?? 0);

            return $fromContext > 0 ? $fromContext : null;
        }

        if ($e instanceof PromptHookFailure) {
            $id = $e->promptResultId();

            return $id !== null && $id > 0 ? $id : null;
        }

        return null;
    }

    private function setLastPromptResultId(?int $id): void
    {
        $this->lastPromptResultIdSet = true;
        $this->lastPromptResultId = $id;
    }

    private function rememberPromptResultId(int $id): void
    {
        if (! in_array($id, $this->lastPromptResultIds, true)) {
            $this->lastPromptResultIds[] = $id;
        }
    }

    /**
     * @return array{value: mixed, prompt_result_id: int|null, prompt_result_ids: list<int>, logical_calls: int}
     */
    private function result(mixed $value, ?int $promptResultId): array
    {
        return [
            'value' => $value,
            'prompt_result_id' => $promptResultId,
            'prompt_result_ids' => $this->lastPromptResultIds,
            'logical_calls' => $this->lastLogicalCalls,
        ];
    }
}
