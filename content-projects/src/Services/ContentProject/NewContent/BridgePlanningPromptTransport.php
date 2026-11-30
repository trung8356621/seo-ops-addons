<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent;

use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookCallerBridge;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookExecutionInput;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookRuntimeResult;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Omnichannel\Addons\Seo\Services\SeoCreateArticleSettingsService;
use InvalidArgumentException;

/**
 * Production transport — moved verbatim from NewContentSuggestionPlannerService::runDiscoveryPrompt.
 * Legacy path: Settings binding (hook_key → SeoPrompt) → PromptRunnerService::run (routing, failover, history).
 */
final class BridgePlanningPromptTransport implements PlanningPromptTransport
{
    public function __construct(
        private readonly PromptHookCallerBridge $promptHookBridge,
        private readonly PromptRunnerService $promptRunner,
        private readonly SeoCreateArticleSettingsService $workflowSettings,
    ) {}

    public function run(
        string $hookKey,
        string $version,
        array $legacyVariables,
        PromptHookExecutionInput $envelope,
    ): array {
        $promptResultId = null;

        $value = $this->promptHookBridge->run(
            hookKey: $hookKey,
            version: $version,
            envelope: $envelope,
            legacyExecute: function () use ($hookKey, $legacyVariables, &$promptResultId): mixed {
                $promptId = $this->workflowSettings->getBoundPromptId($hookKey);
                if ($promptId === null) {
                    throw new InvalidArgumentException(
                        'Keyword Discovery prompt is not bound. Open Settings → Prompt Management / Workflows and ensure Keyword Discovery is provisioned.',
                    );
                }
                $prompt = SeoPrompt::query()->find($promptId);
                if (! $prompt instanceof SeoPrompt) {
                    throw new InvalidArgumentException('Keyword Discovery prompt record is missing.');
                }

                $result = $this->promptRunner->run($prompt, $legacyVariables);
                $promptResultId = $result->id !== null ? (int) $result->id : null;

                return (string) ($result->output_text ?? '');
            },
            mapHookResult: function (PromptHookRuntimeResult $runtimeResult) use (&$promptResultId): mixed {
                $metaId = $runtimeResult->meta['prompt_result_id'] ?? null;
                if (is_numeric($metaId) && (int) $metaId > 0) {
                    $promptResultId = (int) $metaId;
                }

                return $runtimeResult->output['value'] ?? null;
            },
        );

        return [
            'value' => $value,
            'prompt_result_id' => ($promptResultId !== null && $promptResultId > 0) ? $promptResultId : null,
        ];
    }
}
