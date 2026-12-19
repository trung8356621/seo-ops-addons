<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\ApiEvidence;

use Illuminate\Support\Facades\Log;

/**
 * Capability tags for the API Connections list: one badge per capability (best state across its operations),
 * read with one query per owner per request. Unreadable state shows a single "unknown" badge — never "none".
 * Rows that are not SEO provider connections (AI, external agent, storage) get no badge.
 */
final class ApiCapabilityTagPresenter
{
    private const RANK = [ApiCapabilityCatalog::STATE_VERIFIED => 5, ApiCapabilityCatalog::STATE_STALE => 4, ApiCapabilityCatalog::STATE_DISCOVERED => 3, ApiCapabilityCatalog::STATE_DECLARED => 2, ApiCapabilityCatalog::STATE_FAILED => 1];

    /** @var array<int, array<string, array<string, string>>|null> owner => connection_ref => capability => state */
    private array $cache = [];

    public function __construct(private readonly ApiCapabilityStore $store) {}

    /**
     * @return list<string> "capability|state" tokens for the row (empty for non-capability rows)
     */
    public function tokens(int $ownerId, string $connectionRef): array
    {
        if (! ApiCapabilityCatalog::isValidConnectionRef($connectionRef) || ! preg_match('/^(serp|dfs|ext|gsc):/', $connectionRef)) {
            return [];
        }
        if (! array_key_exists($ownerId, $this->cache)) {
            $this->cache[$ownerId] = $this->load($ownerId);
        }
        $map = $this->cache[$ownerId];
        if ($map === null) {
            return ['*|'.ApiCapabilityCatalog::STATE_UNKNOWN];
        }
        $out = [];
        foreach ($map[$connectionRef] ?? [] as $cap => $state) {
            $out[] = $cap.'|'.$state;
        }

        return $out;
    }

    public static function label(string $token): string
    {
        [$cap, $state] = array_pad(explode('|', $token, 2), 2, ApiCapabilityCatalog::STATE_UNKNOWN);
        $stateLabel = (string) __('seo-content-ai::filament.api_connections.capability_state_'.$state);

        return ($cap === '*' ? '' : $cap.' · ').$stateLabel;
    }

    public static function color(string $token): string
    {
        return match (explode('|', $token, 2)[1] ?? '') {
            ApiCapabilityCatalog::STATE_VERIFIED => 'success',
            ApiCapabilityCatalog::STATE_DISCOVERED => 'info',
            ApiCapabilityCatalog::STATE_STALE => 'warning',
            ApiCapabilityCatalog::STATE_FAILED => 'danger',
            default => 'gray',
        };
    }

    /** @return array<string, array<string, string>>|null */
    private function load(int $ownerId): ?array
    {
        try {
            app(ApiEvidenceService::class)->connections($ownerId); // lazy declaration sync (insert-or-ignore)
            $map = [];
            foreach ($this->store->list($ownerId) as $row) {
                $cur = $map[$row['connection_ref']][$row['capability']] ?? null;
                if ($cur === null || (self::RANK[$row['effective_state']] ?? 0) > (self::RANK[$cur] ?? 0)) {
                    $map[$row['connection_ref']][$row['capability']] = $row['effective_state'];
                }
            }

            return $map;
        } catch (\Throwable $e) {
            Log::warning('api_evidence.capability_tags_unreadable', ['owner_id' => $ownerId, 'error' => ApiEvidenceRedactor::redact($e->getMessage())]);

            return null;
        }
    }
}
