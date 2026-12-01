<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\LanguageRepair;

use RuntimeException;

/**
 * Compiles the versioned `article.language.repair` hook with only the affected blocks.
 */
final class LanguageRepairPromptBuilder
{
    public const HOOK_KEY = 'article.language.repair';

    public const HOOK_VERSION = '0.1.0';

    private const LANGUAGE_NAMES = [
        'vi' => 'Vietnamese',
        'en' => 'English',
        'th' => 'Thai',
        'id' => 'Indonesian',
        'ms' => 'Malay',
        'fr' => 'French',
        'de' => 'German',
        'es' => 'Spanish',
    ];

    /**
     * @param  list<array{issue_id: int, text: string, foreign_tokens: list<string>, section_heading: string, article_title: string}>  $items
     */
    public function compile(string $language, array $items): string
    {
        $payload = array_map(static fn (array $item): array => [
            'issue_id' => $item['issue_id'],
            'article_title' => mb_substr($item['article_title'], 0, 160),
            'section_heading' => mb_substr($item['section_heading'], 0, 160),
            'foreign_tokens' => array_values($item['foreign_tokens']),
            'text' => $item['text'],
        ], $items);

        return strtr($this->template(), [
            '{{language}}' => self::LANGUAGE_NAMES[$language] ?? $language,
            '{{items}}' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]',
        ]);
    }

    private function template(): string
    {
        $path = dirname(__DIR__, 4).'/ai-prompt/resources/prompt-hooks/v01/'.self::HOOK_KEY.'@'.self::HOOK_VERSION.'.json';
        if (! is_file($path)) {
            throw new RuntimeException('language_repair_prompt_missing');
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        $template = is_array($decoded['template'] ?? null) ? $decoded['template'] : [];
        $system = trim((string) ($template['system'] ?? ''));
        $user = trim((string) ($template['user'] ?? ''));
        if ($system === '' || $user === '') {
            throw new RuntimeException('language_repair_prompt_missing');
        }

        return $system."\n\n".$user;
    }
}
