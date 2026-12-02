<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Support;

use Omnichannel\Addons\AiPrompt\DataTransfer\RoutedAiCandidate;
use Omnichannel\Addons\AiPrompt\Models\SeoAiModel;

/**
 * Opt-in, per-candidate reasoning control.
 *
 * A caller may pass `candidate_reasoning` (e.g. ['effort' => 'low']) in executor options. It is
 * forwarded as the provider `reasoning` request parameter ONLY to runtime candidates that
 * (1) are served by the OpenAI-compatible protocol adapter (the only adapter that forwards
 * `reasoning`) and (2) whose provider catalog lists `reasoning` in
 * capabilities.provider_metadata.supported_parameters. Other candidates get no reasoning
 * parameter at all. Without the option nothing changes (all existing hooks are unaffected).
 */
final class CandidateReasoningControl
{
    public const OPTION = 'candidate_reasoning';

    /** Providers with dedicated clients that never forward `reasoning`. */
    private const NON_FORWARDING_PROVIDERS = [
        ApiConnectionProviders::GEMINI,
        ApiConnectionProviders::CLAUDE,
        ApiConnectionProviders::DEEPSEEK,
    ];

    /**
     * @param  array<string, mixed>  $callOptions  options about to be sent to the provider client
     * @param  array<string, mixed>  $requestOptions  options the caller passed to the executor
     * @return array{options: array<string, mixed>, status: string}
     */
    public function apply(array $callOptions, array $requestOptions, RoutedAiCandidate $candidate): array
    {
        unset($callOptions[self::OPTION]);
        $wanted = $requestOptions[self::OPTION] ?? null;
        if (! is_array($wanted) || $wanted === []) {
            return ['options' => $callOptions, 'status' => 'not_requested'];
        }
        if (! $this->supports($candidate, 'reasoning')) {
            // Unsupported candidate: send the request exactly as without the option.
            return ['options' => $callOptions, 'status' => 'unsupported'];
        }
        $callOptions['reasoning'] = $wanted;

        return ['options' => $callOptions, 'status' => 'applied'];
    }

    public function supports(RoutedAiCandidate $candidate, string $parameter): bool
    {
        $provider = strtolower((string) $candidate->connection->provider);
        if (in_array($provider, self::NON_FORWARDING_PROVIDERS, true)) {
            return false;
        }

        $row = null;
        if ((int) ($candidate->seoAiModelId ?? 0) > 0) {
            $row = SeoAiModel::query()->find((int) $candidate->seoAiModelId);
        }
        if (! $row instanceof SeoAiModel) {
            $row = SeoAiModel::query()
                ->where('api_connection_id', (int) $candidate->connection->id)
                ->where('raw_model_name', $candidate->model)
                ->first();
        }
        if (! $row instanceof SeoAiModel) {
            return false;
        }
        $caps = is_array($row->capabilities) ? $row->capabilities : [];
        $supported = $caps['provider_metadata']['supported_parameters'] ?? null;

        return is_array($supported) && in_array($parameter, $supported, true);
    }
}
