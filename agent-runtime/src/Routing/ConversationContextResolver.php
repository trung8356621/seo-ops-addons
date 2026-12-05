<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Routing;

/**
 * Skill Retrieval V1: decides whether the current message stands alone or continues the previous
 * turn. A follow-up ("còn trang sau không?", "so với tháng trước?") inherits the previous turn's
 * skill; a message with its own strong evidence (regex hit or a confident standalone retrieval)
 * switches skill freely. Only user turns are used; assistant text is never evidence.
 */
final class ConversationContextResolver
{
    /** @param list<string> $markers @param list<string> $switchMarkers */
    public function __construct(private readonly array $markers, private readonly int $maxHistory = 6, private readonly array $switchMarkers = []) {}

    public static function fromCatalog(ToolCardCatalog $catalog): self
    {
        $section = $catalog->section('context');

        return new self(array_map('strval', (array) ($section['followup_markers'] ?? [])), (int) ($section['max_history_messages'] ?? 6),
            array_map('strval', (array) ($section['switch_markers'] ?? [])));
    }

    /**
     * @param  list<array{role: string, content: string}>  $history
     * @return array{previous_user: string, earlier: list<array{role: string, content: string}>}|null
     */
    public function previousTurn(array $history): ?array
    {
        $history = array_slice(array_values(array_filter($history, static fn ($m): bool => is_array($m) && isset($m['role'], $m['content']))), -$this->maxHistory);
        for ($i = count($history) - 1; $i >= 0; $i--) {
            if ($history[$i]['role'] === 'user' && trim((string) $history[$i]['content']) !== '') {
                return ['previous_user' => trim((string) $history[$i]['content']), 'earlier' => array_slice($history, 0, $i)];
            }
        }

        return null;
    }

    public function hasFollowupMarker(string $message): bool
    {
        return $this->containsAny($message, $this->markers);
    }

    /** Explicit topic change ("giờ xem...", "back to keywords"): the message is routed on its own. */
    public function hasSwitchMarker(string $message): bool
    {
        return $this->containsAny($message, $this->switchMarkers);
    }

    /** @param list<string> $markers */
    private function containsAny(string $message, array $markers): bool
    {
        $text = ' '.trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', InputNormalizer::fold($message)) ?? '').' ';
        foreach ($markers as $marker) {
            $m = trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', InputNormalizer::fold($marker)) ?? '');
            if ($m !== '' && str_contains($text, ' '.$m.' ')) {
                return true;
            }
        }

        return false;
    }

    public function isShort(string $message): bool
    {
        return count(preg_split('/\s+/u', trim($message), -1, PREG_SPLIT_NO_EMPTY) ?: []) <= 5;
    }
}
