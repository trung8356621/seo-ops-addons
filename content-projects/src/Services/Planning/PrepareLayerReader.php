<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use App\Models\Site;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Services\BusinessFacts\BusinessFactVersions;
use Omnichannel\Addons\ContentProjects\Services\Foundation\IndustryContextNativeService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\MasterStrategyService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\WebsiteDirectionVersions;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchReadiness;

/**
 * The approved Prepare of one website, layer by layer, for the trial plan, the Prepare check, the impact analysis and
 * the Idea context. It calls the reads Prepare already has and keeps no rule of its own.
 *
 * One promise the callers rely on: a layer that could not be read is `unreadable`, never `missing`. A website with an
 * unreadable layer has no basis_ref, so nothing is ever called "changed" or "short" because of a failed read.
 */
final class PrepareLayerReader
{
    public const LAYERS = ['industry_context', 'market_research', 'website_direction', 'master_strategy', 'keyword_foundation', 'business_facts'];

    public const OK = 'ok';

    public const MISSING = 'missing';

    public const UNREADABLE = 'unreadable';

    /** @var (callable(string, int): mixed)|null */
    private $source = null;

    /**
     * Tests give the raw answer of the read of a layer (null = nothing there) or throw as a broken read does.
     *
     * @param  (callable(string $layer, int $siteId): mixed)|null  $source
     */
    public function withSource(?callable $source): self
    {
        $clone = clone $this;
        $clone->source = $source;

        return $clone;
    }

    /**
     * @param  list<string>  $layers
     * @return array{site_id: int, layers: array<string, array<string, mixed>>, missing: list<string>, read_errors: list<string>, basis_ref: ?string}
     */
    public function site(int $siteId, array $layers = self::LAYERS): array
    {
        $out = [];
        foreach ($layers as $layer) {
            $out[$layer] = $this->layer($siteId, $layer);
        }
        $with = static fn (string $status): array => array_keys(array_filter($out, static fn (array $l): bool => $l['status'] === $status));
        $unreadable = $with(self::UNREADABLE);

        return [
            'site_id' => $siteId,
            'layers' => $out,
            'missing' => $with(self::MISSING),
            'read_errors' => $unreadable,
            'basis_ref' => $unreadable !== [] ? null : self::basisRef(array_map(static fn (array $l): ?string => $l['ref'], $out)),
        ];
    }

    /** @return array{status: string, ref: ?string, version: mixed, approved_at: ?string, data: ?array<string, mixed>, reason: ?string, error: ?string} */
    public function layer(int $siteId, string $layer): array
    {
        try {
            return $this->read($siteId, $layer);
        } catch (\Throwable $e) {
            Log::warning('planning.prepare_layer.read_failed', ['site_id' => $siteId, 'layer' => $layer, 'error' => $e->getMessage()]);

            return ['status' => self::UNREADABLE, 'ref' => null, 'version' => null, 'approved_at' => null, 'data' => null, 'reason' => 'read_failed', 'error' => 'Chưa đọc được dữ liệu này.'];
        }
    }

    /** @param array<string, ?string> $refs layer => ref */
    public static function basisRef(array $refs): string
    {
        ksort($refs);

        return 'bas_'.substr(hash('sha256', (string) json_encode($refs, JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    /** @return array<string, mixed> */
    private function read(int $siteId, string $layer): array
    {
        $raw = $this->source !== null ? ($this->source)($layer, $siteId) : $this->raw($siteId, $layer);
        $raw = is_array($raw) ? $raw : null;
        if ($layer === 'market_research' && ($raw['reason'] ?? null) === 'read_failed') {
            throw new \RuntimeException('market research read failed');
        }
        $version = match ($layer) {
            'industry_context' => $raw['core_revision_id'] ?? null,
            'market_research' => $raw['snapshot_ref'] ?? null,
            'keyword_foundation' => ($raw['unlocked'] ?? false) === true ? ($raw['run_ref'] ?? null) : null,
            'business_facts' => $raw['ref'] ?? null,
            default => $raw['version'] ?? null,
        };
        $ok = $raw !== null && ($raw['available'] ?? true) !== false && $version !== null && $version !== '';
        $ref = match ($layer) {
            'industry_context' => 'ic:'.$siteId.':'.($raw['industry_context_key'] ?? '').'@'.$version,
            'market_research' => 'mr:'.$siteId.':'.$version,
            'website_direction' => 'wd:'.$siteId.':'.$version,
            'master_strategy' => 'ms:'.$siteId.':'.$version,
            'keyword_foundation' => 'kf:'.$siteId.':'.$version.(isset($raw['verified_at']) ? '@'.$raw['verified_at'] : ''),
            'business_facts' => 'bf:'.$siteId.':'.$version,
        };
        $approved = $raw['approved_at'] ?? $raw['confirmed_at'] ?? $raw['verified_at'] ?? null;

        return [
            'status' => $ok ? self::OK : self::MISSING,
            'ref' => $ok ? $ref : null,
            'version' => $ok ? $version : null,
            'approved_at' => $approved !== null ? (string) $approved : null,
            'data' => $raw,
            'reason' => $ok ? null : (string) ($raw['reason'] ?? 'not_approved'),
            'error' => null,
        ];
    }

    /** @return array<string, mixed>|null */
    private function raw(int $siteId, string $layer): ?array
    {
        return match ($layer) {
            'industry_context' => app(IndustryContextNativeService::class)->payloadForSite($siteId, true),
            'market_research' => app(MarketResearchReadiness::class)->compactForSite($siteId),
            'website_direction' => $this->hasTable('seo_website_direction_versions', WebsiteDirectionVersions::ready()) ? app(WebsiteDirectionVersions::class)->active($siteId) : null,
            'master_strategy' => app(MasterStrategyService::class)->active($siteId),
            'keyword_foundation' => $this->hasTable('seo_site_foundations', SiteFoundationService::ready()) ? app(SiteFoundationService::class)->status($siteId, false) : null,
            'business_facts' => $this->hasTable('seo_business_fact_sites', BusinessFactVersions::ready()) ? app(BusinessFactVersions::class)->forSite(Site::query()->findOrFail($siteId)) : null,
            default => throw new \InvalidArgumentException('Unknown Prepare layer.'),
        };
    }

    /** ready() of the services answers false for a table that is not there and for a broken connection alike: ask again, loudly. */
    private function hasTable(string $table, bool $ready): bool
    {
        return $ready || Schema::connection('omi_seo_ai')->hasTable($table);
    }
}
