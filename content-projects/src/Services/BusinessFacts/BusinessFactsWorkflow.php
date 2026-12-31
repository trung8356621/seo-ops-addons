<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\BusinessFacts;

use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor;
use App\Models\User;
use Omnichannel\Addons\AiPrompt\Services\BusinessFacts\BusinessFacts;
use Omnichannel\Addons\AiPrompt\Services\BusinessFacts\BusinessFactVersions;
use RuntimeException;

/**
 * Business facts for the Native Manager (industry/facts…). Reads are limited to the websites of the person; what may be
 * saved is decided by {@see BusinessFactVersions}. Prepare does not ask for these facts and does not wait for them.
 */
final class BusinessFactsWorkflow
{
    public const ACTIONS = ['facts' => false, 'facts-history' => false, 'facts-articles' => false, 'facts-seen' => false, 'facts-websites' => false, 'facts-evidence' => false, 'facts-save' => true, 'facts-scan' => true];

    public function __construct(private readonly BusinessFactVersions $versions, private readonly ArticleFactCheck $check, private readonly BusinessFactEvidence $evidence) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(string $action, array $input, ExternalAgentManagerActor $actor): array
    {
        $owner = (int) ($actor->accountOwnerId ?? 0);
        $mine = array_values(array_map('intval', $actor->siteIds));
        $sites = $this->sites($input, $mine);
        $month = preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/', (string) ($input['month'] ?? '')) === 1 ? (string) $input['month'] : '';

        return match ($action) {
            'facts' => $this->overview($owner, $mine),
            'facts-history' => ['versions' => $this->people($this->versions->history($owner, (string) ($input['key'] ?? ''), $mine))],
            'facts-articles' => $this->check->articles($sites, in_array($input['level'] ?? '', ['red', 'yellow'], true) ? $input['level'] : '', isset(BusinessFacts::KINDS[$input['kind'] ?? '']) ? $input['kind'] : '', max(1, (int) ($input['page'] ?? 1)), $month),
            'facts-seen' => ['seen' => $this->check->seen($sites) ?: new \stdClass, 'checked' => $this->check->summary($sites, null)['checked']],
            'facts-websites' => $this->evidence->websites($mine),
            'facts-evidence' => $this->evidence->gather($sites),
            'facts-save' => ['business' => $this->people([$this->versions->save($owner, $input, $actor->userId, $mine)])[0]],
            'facts-scan' => $this->check->scan($sites, max(0, (int) ($input['after'] ?? 0)), 100, array_slice(array_values(array_filter(array_map('intval', (array) ($input['article_ids'] ?? [])))), 0, 1000), $month, (bool) ($input['with_text'] ?? false)),
            default => throw new RuntimeException('UNKNOWN_ACTION: Unknown business facts action.', 404),
        };
    }

    /**
     * @param  list<int>  $mine
     * @return array<string, mixed>
     */
    private function overview(int $owner, array $mine): array
    {
        $all = $this->people($this->versions->all($owner, $mine));
        foreach ($all as &$b) {
            $b['check'] = $this->check->summary($b['site_ids'], $b['key'].'@'.$b['version']);
        }

        return [
            'ready' => BusinessFactVersions::ready(),
            'businesses' => $all,
            'unbound_site_ids' => array_values(array_diff($mine, ...array_column($all, 'site_ids'))),
            'kinds' => array_map(static fn (string $k, array $d): array => ['key' => $k, 'label' => $d['label'], 'many' => $d['many'], 'figure' => $d['unit'] !== null], array_keys(BusinessFacts::KINDS), BusinessFacts::KINDS),
        ];
    }

    /**
     * The websites a request is about, inside those of the person. None named: all of them.
     *
     * @param  array<string, mixed>  $input
     * @param  list<int>  $mine
     * @return list<int>
     */
    private function sites(array $input, array $mine): array
    {
        $asked = $input['site_ids'] ?? null;
        if (is_string($asked)) {
            $asked = explode(',', $asked);
        }
        if (! is_array($asked) || $asked === []) {
            return $mine;
        }
        $asked = array_values(array_unique(array_map('intval', $asked)));
        if (array_diff($asked, $mine) !== []) {
            throw new RuntimeException('BUSINESS_FORBIDDEN: Có website ngoài phạm vi của bạn.', 403);
        }

        return $asked;
    }

    /**
     * Names of the people who confirmed, instead of their numbers only.
     *
     * @param  list<array<string, mixed>>  $versions
     * @return list<array<string, mixed>>
     */
    private function people(array $versions): array
    {
        $ids = array_merge(array_column($versions, 'confirmed_by'), ...array_map(static fn (array $v): array => array_column($v['facts'], 'confirmed_by'), $versions));
        $names = User::query()->whereIn('id', array_unique($ids))->pluck('name', 'id');

        return array_map(static fn (array $v): array => [
            'confirmed_by_name' => $names[$v['confirmed_by']] ?? null,
            'facts' => array_map(static fn (array $f): array => $f + (isset($f['confirmed_by']) ? ['confirmed_by_name' => $names[$f['confirmed_by']] ?? null] : []), $v['facts']),
        ] + $v, $versions);
    }
}
