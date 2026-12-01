<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\LanguageRepair;

/**
 * BLR-C validation of one structured model response. Each repair is judged on its own;
 * a bad entry never poisons the others.
 */
final class LanguageRepairOutputValidator
{
    public function __construct(
        private readonly UnexpectedUnicodeScriptDetector $detector = new UnexpectedUnicodeScriptDetector(),
        private readonly LanguageRepairTextDiff $diff = new LanguageRepairTextDiff(),
    ) {}

    /**
     * @param  list<array{issue_id: int, text: string, target_language: string, protected_terms?: list<string>}>  $items
     * @return array{decoded: bool, results: array<int, array{ok: bool, code: string|null, repaired_text: string|null, edits: list<array<string, mixed>>}>}
     */
    public function validate(array $items, string $rawOutput): array
    {
        $entries = $this->decode($rawOutput);
        $results = [];
        if ($entries === null) {
            foreach ($items as $item) {
                $results[$item['issue_id']] = $this->reject('invalid_json');
            }

            return ['decoded' => false, 'results' => $results];
        }

        $byId = [];
        $duplicates = [];
        foreach ($entries as $entry) {
            if (! is_array($entry) || ! isset($entry['issue_id']) || ! is_numeric($entry['issue_id'])) {
                continue;
            }
            $id = (int) $entry['issue_id'];
            if (isset($byId[$id])) {
                $duplicates[$id] = true;
            }
            $byId[$id] = $entry;
        }

        foreach ($items as $item) {
            $id = $item['issue_id'];
            if (isset($duplicates[$id])) {
                $results[$id] = $this->reject('duplicate_result');

                continue;
            }
            if (! isset($byId[$id])) {
                $results[$id] = $this->reject('missing_result');

                continue;
            }
            $results[$id] = $this->validateOne($item, $byId[$id]);
        }

        return ['decoded' => true, 'results' => $results];
    }

    /**
     * @param array{issue_id: int, text: string, target_language: string, protected_terms?: list<string>} $item
     * @param array<string, mixed> $entry
     * @return array{ok: bool, code: string|null, repaired_text: string|null, edits: list<array<string, mixed>>}
     */
    public function validateOne(array $item, array $entry): array
    {
        $raw = $entry['repaired_text'] ?? null;
        if (! is_string($raw)) {
            return $this->reject('repaired_text_missing');
        }
        $repaired = ArticleTextBlockIndex::normalize($raw);
        $source = ArticleTextBlockIndex::normalize($item['text']);
        if ($repaired === '') {
            return $this->reject('repaired_text_empty');
        }
        if (preg_match('/[<>]|\[\/?[a-z_]+/iu', $repaired) === 1 && preg_match('/[<>]|\[\/?[a-z_]+/iu', $source) !== 1) {
            return $this->reject('markup_introduced');
        }

        $protected = $item['protected_terms'] ?? [];
        $sourceIssues = $this->detector->detect($source, $item['target_language'], [], $protected);
        if ($sourceIssues === []) {
            return $this->reject('source_no_longer_contaminated');
        }
        if ($this->detector->detect($repaired, $item['target_language'], [], $protected) !== []) {
            return $this->reject('contamination_remaining');
        }
        if ($this->numbers($source) !== $this->numbers($repaired)) {
            return $this->reject('numbers_changed');
        }

        $foreignChars = [];
        foreach ($sourceIssues as $issue) {
            foreach (preg_split('//u', (string) $issue['token'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $character) {
                $foreignChars[$character] = $character;
            }
        }
        $diff = $this->diff->edits($source, $repaired, array_values($foreignChars));
        if (! $diff['ok']) {
            return $this->reject((string) $diff['code']);
        }

        return ['ok' => true, 'code' => null, 'repaired_text' => $repaired, 'edits' => $diff['edits']];
    }

    /** @return list<mixed>|null */
    private function decode(string $raw): ?array
    {
        $text = trim($raw);
        $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $text) ?? $text;
        $decoded = json_decode(trim($text), true);
        if (! is_array($decoded) || ! is_array($decoded['repairs'] ?? null) || ! array_is_list($decoded['repairs'])) {
            return null;
        }

        return $decoded['repairs'];
    }

    /** @return list<string> */
    private function numbers(string $text): array
    {
        preg_match_all('/\d+(?:[.,]\d+)*/u', $text, $matches);
        $numbers = $matches[0];
        sort($numbers);

        return $numbers;
    }

    /** @return array{ok: false, code: string, repaired_text: null, edits: list<array<string, mixed>>} */
    private function reject(string $code): array
    {
        return ['ok' => false, 'code' => $code, 'repaired_text' => null, 'edits' => []];
    }
}
