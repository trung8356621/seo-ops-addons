<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\Vocabulary;

/**
 * Task 1B.2 — final Vocabulary (after merge, dedupe and codec cap) plus its statistics.
 */
final class VocabularySupplementResult
{
    /**
     * @param  array<string, list<string>>  $groups
     * @param  array<string, mixed>  $stats
     */
    public function __construct(
        public readonly array $groups,
        public readonly string $markdown,
        public readonly array $stats,
    ) {}
}
