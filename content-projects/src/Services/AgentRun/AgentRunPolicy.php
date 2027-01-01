<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\AgentRun;

use App\Api\ExternalAgent\Contracts\ExternalAgentRunPolicy;

/**
 * What a run of the Desktop Agent may read (AG-02 P17A): exactly the actions its tools call. A new tool has to add its
 * action here, otherwise the server refuses it. Writes are never listed: a run only proposes them.
 */
final class AgentRunPolicy implements ExternalAgentRunPolicy
{
    public const READS = [
        'planning.prepare-audit' => 'POST', 'planning.prepare-readiness' => 'GET', 'planning.prepare-impact' => 'POST', 'planning.plan-simulate' => 'POST', 'planning.ideas' => 'GET', 'planning.idea-basis' => 'GET', 'planning.session-board' => 'GET',
        // Shared by the whole account: only what the writers can still take, see SETTINGS.
        'planning.settings' => 'GET',
        'keyword-store.overview' => 'GET', 'keyword-store.site' => 'GET', 'keyword-store.search' => 'GET',
        'foundation.strategy' => 'GET', 'seo-audit.drafts' => 'GET', 'generation.queue' => 'GET',
    ];

    private const SETTINGS = ['month', 'team_capacity', 'team_used', 'team_remaining', 'usage_available', 'usage_error'];

    private const WRITER = ['id', 'name', 'capacity', 'used', 'remaining', 'counted', 'usage_available'];

    public function method(string $workflow, string $action): ?string
    {
        return self::READS[$workflow.'.'.$action] ?? null;
    }

    public function sitesNamed(array $input): array
    {
        $found = [];
        $this->collect($input, $found);

        return array_values(array_map('intval', array_keys($found)));
    }

    public function answer(string $workflow, string $action, array $body, array $siteIds, array $outside): array
    {
        if ($workflow.'.'.$action === 'planning.settings' && ! isset($body['error'])) {
            $c = (array) ($body['capacity'] ?? []);
            $body = ['capacity' => array_intersect_key($c, array_flip(self::SETTINGS)) + ['writers' => array_map(static fn ($w): array => array_intersect_key((array) $w, array_flip(self::WRITER)), array_values((array) ($c['writers'] ?? [])))]];
        }
        $found = [];
        $this->collect($body, $found, $outside);

        return ['body' => $body, 'outside' => array_values(array_diff(array_map('intval', array_keys($found)), $siteIds))];
    }

    /**
     * @param  array<int|string, mixed>  $node
     * @param  array<int, true>  $found
     * @param  array<int, string>  $outside  also recognised by their domain when a field holds just that
     */
    private function collect(array $node, array &$found, array $outside = []): void
    {
        foreach ($node as $key => $value) {
            if (is_object($value)) {
                $value = json_decode((string) json_encode($value), true);
            }
            $name = (string) $key;
            if (is_array($value)) {
                if (preg_match('/(^|_)site_ids$/', $name) === 1 || (in_array($name, ['sites', 'websites'], true) && array_is_list($value))) {
                    foreach ($value as $id) {
                        if (is_numeric($id) && (int) $id > 0) {
                            $found[(int) $id] = true;
                        }
                    }
                } elseif (preg_match('/^(site_weights|weights|by_site|sites|websites)$/', $name) === 1) {
                    foreach (array_keys($value) as $id) { // keyed by website
                        if (is_numeric($id) && (int) $id > 0) {
                            $found[(int) $id] = true;
                        }
                    }
                }
                $this->collect($value, $found, $outside);

                continue;
            }
            if (preg_match('/(^|_)site_id$/', $name) === 1 && is_numeric($value) && (int) $value > 0) {
                $found[(int) $value] = true;
            } elseif (is_string($value)) {
                if (preg_match('/^site:(\d+)$/', trim($value), $m) === 1) {
                    $found[(int) $m[1]] = true;
                } elseif ($outside !== [] && ($id = array_search(mb_strtolower(trim($value)), $outside, true)) !== false && trim($value) !== '') {
                    $found[(int) $id] = true;
                }
            }
        }
    }
}
