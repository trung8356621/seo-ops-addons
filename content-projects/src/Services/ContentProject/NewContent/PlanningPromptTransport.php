<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent;

use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookExecutionInput;

/**
 * One physical Planning prompt call (Prompt Hook bridge / legacy bound SeoPrompt).
 * Seam for {@see PlanningDiscoveryPromptExecutor} so mock AI responses can be injected in tests.
 */
interface PlanningPromptTransport
{
    /**
     * @param  array<string, mixed>  $legacyVariables
     * @return array{value: mixed, prompt_result_id: int|null}
     */
    public function run(
        string $hookKey,
        string $version,
        array $legacyVariables,
        PromptHookExecutionInput $envelope,
    ): array;
}
