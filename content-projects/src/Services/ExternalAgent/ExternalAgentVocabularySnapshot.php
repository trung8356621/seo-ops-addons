<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ExternalAgent;

use Omnichannel\Addons\AiPrompt\Services\Vocabulary\VocabularySupplementPlan;
use Omnichannel\Addons\Content\Models\SeoArticle;

/**
 * Task 1B.2 — Native Agent turn state for Internal Vocabulary.
 *
 * step_input(vocabulary) assembles Internal Vocabulary once and returns it as an opaque, HMAC-signed
 * snapshot; the agent echoes it to step_input(paid_writing) and article.result_write so the Vocabulary
 * Prompt, the Writing Prompt and the Result Write use the SAME Internal set without a second Semantic
 * retrieval. Nothing is stored server side (no cache module, no Article metadata).
 *
 * The snapshot is bound to a fingerprint of the generation input (site, article, Focus, Title, Outline,
 * resolved base variables). Any change — other Article/Site, edited Outline, new input — invalidates it,
 * as do a bad signature and expiry; the caller then re-assembles.
 */
final class ExternalAgentVocabularySnapshot
{
    public const VERSION = 1;

    /** One Generate turn; long enough for slow agents, short enough not to outlive the turn. */
    public const TTL_SECONDS = 6 * 3600;

    /**
     * @param  array<string, mixed>  $base  ExternalAgentGenerationInputService::forTask()/forArticle()
     */
    public static function fingerprint(array $base, string $outline): string
    {
        $variables = is_array($base['variables'] ?? null) ? $base['variables'] : [];
        $scalars = [];
        foreach ($variables as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $scalars[(string) $key] = $value;
            }
        }
        ksort($scalars);
        $article = $base['article'] ?? null;

        return hash('sha256', (string) json_encode([
            'v' => self::VERSION,
            'site_id' => (int) ($base['site_id'] ?? 0),
            'article_id' => $article instanceof SeoArticle ? (int) $article->id : null,
            'task_type' => $base['task_type'] ?? null,
            'focus' => trim((string) ($variables['focus_keyword'] ?? $variables['keyword'] ?? $variables['input'] ?? '')),
            'title' => trim((string) ($variables['post_title'] ?? $variables['title'] ?? '')),
            'outline' => hash('sha256', self::normalizeOutline($outline)),
            'variables' => hash('sha256', (string) json_encode($scalars, JSON_UNESCAPED_UNICODE)),
        ], JSON_UNESCAPED_UNICODE));
    }

    public static function encode(VocabularySupplementPlan $plan, string $fingerprint, ?int $now = null): string
    {
        $payload = self::base64url((string) json_encode([
            'v' => self::VERSION,
            'fp' => $fingerprint,
            'iat' => $now ?? time(),
            'groups' => $plan->internalGroups,
            'candidates' => $plan->candidates,
            'sources' => $plan->sources,
            'domain_links' => $plan->domainLinks,
        ], JSON_UNESCAPED_UNICODE));

        return $payload.'.'.self::sign($payload);
    }

    /**
     * @return array{status: 'valid'|'absent'|'malformed'|'invalid_signature'|'expired'|'input_changed', data: ?array<string, mixed>}
     */
    public static function decode(?string $snapshot, string $fingerprint, ?int $now = null): array
    {
        $snapshot = trim((string) $snapshot);
        if ($snapshot === '') {
            return ['status' => 'absent', 'data' => null];
        }
        $parts = explode('.', $snapshot);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return ['status' => 'malformed', 'data' => null];
        }
        if (! hash_equals(self::sign($parts[0]), $parts[1])) {
            return ['status' => 'invalid_signature', 'data' => null];
        }
        $data = json_decode((string) self::unbase64url($parts[0]), true);
        if (! is_array($data) || ($data['v'] ?? null) !== self::VERSION || ! is_array($data['groups'] ?? null)) {
            return ['status' => 'malformed', 'data' => null];
        }
        if (($now ?? time()) - (int) ($data['iat'] ?? 0) > self::TTL_SECONDS) {
            return ['status' => 'expired', 'data' => null];
        }
        if (! hash_equals((string) ($data['fp'] ?? ''), $fingerprint)) {
            return ['status' => 'input_changed', 'data' => null];
        }

        $groups = [];
        foreach ($data['groups'] as $heading => $items) {
            if (is_string($heading) && is_array($items)) {
                $groups[$heading] = array_values(array_filter(array_map(
                    static fn (mixed $i): string => is_scalar($i) ? trim((string) $i) : '',
                    $items,
                ), static fn (string $i): bool => $i !== ''));
            }
        }
        $data['groups'] = $groups;

        return ['status' => 'valid', 'data' => $data];
    }

    private static function normalizeOutline(string $outline): string
    {
        $outline = str_replace(["\r\n", "\r"], "\n", trim($outline));

        return (string) preg_replace('/[ \t]+$/m', '', $outline);
    }

    private static function sign(string $payload): string
    {
        $key = (string) config('app.key', '');
        if (str_starts_with($key, 'base64:')) {
            $key = (string) base64_decode(substr($key, 7), true);
        }

        return self::base64url(hash_hmac('sha256', 'external-agent-vocabulary|'.$payload, $key, true));
    }

    private static function base64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function unbase64url(string $encoded): string|false
    {
        return base64_decode(strtr($encoded, '-_', '+/'), true);
    }
}
