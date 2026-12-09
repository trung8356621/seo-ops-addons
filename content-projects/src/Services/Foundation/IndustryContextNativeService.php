<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use App\IndustryContext\IndustryAuxiliarySchema;
use App\IndustryContext\IndustryContextExpiry;
use App\IndustryContext\IndustryContextProfileManager;
use App\IndustryContext\IndustryContextSchema;
use App\Models\IndustryContextProfile;
use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Omnichannel\Addons\AiPrompt\Services\PromptOwnership\IndustryContextGenerationService;
use RuntimeException;
use Throwable;

/**
 * Native Manager Step 0 — Industry Context overview, Auto Group proposals, bind/confirm, generate persistence.
 * SSOT remains IndustryContextProfile* in core; this service does not fork schema/engine.
 */
final class IndustryContextNativeService
{
    public const C = 'omi_seo_ai';

    public function __construct(
        private readonly IndustryContextProfileManager $manager,
        private readonly FoundationSiteContextService $siteContext,
    ) {}

    public static function proposalsReady(): bool
    {
        return Schema::connection(self::C)->hasTable('seo_industry_group_proposals');
    }

    /**
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function overview(array $siteIds): array
    {
        $siteIds = array_values(array_unique(array_filter(array_map('intval', $siteIds), static fn (int $id): bool => $id > 0)));
        $profiles = IndustryContextProfile::query()->logicalRepresentatives()->orderBy('name')->get();
        $bindings = $this->bindingsForSites($siteIds);
        $byKey = [];
        foreach ($bindings as $siteId => $key) {
            if ($key === '') {
                continue;
            }
            $byKey[$key][] = $siteId;
        }

        $industries = [];
        foreach ($profiles as $core) {
            $key = (string) $core->key;
            $activeCore = $this->manager->active($key, IndustryContextProfile::TYPE_CORE) ?? $core;
            $types = [];
            foreach ([IndustryContextProfile::TYPE_CORE, IndustryContextProfile::TYPE_DISCOVERY, IndustryContextProfile::TYPE_BREAKOUT, IndustryContextProfile::TYPE_MATCH] as $type) {
                $active = $this->manager->active($key, $type);
                $types[$type] = [
                    'has_active' => $active !== null,
                    'revision_id' => $active?->getKey(),
                    'updated_at' => $active?->updated_at?->toIso8601String(),
                    'expires_at' => $active?->expires_at?->toIso8601String(),
                    'expiry_status' => IndustryContextExpiry::status($active?->expires_at),
                    'stale' => $active !== null ? $this->manager->isStale($active) : false,
                ];
            }
            $siteList = [];
            foreach ($byKey[$key] ?? [] as $sid) {
                $siteList[] = $this->siteRow($sid, $key);
            }
            $industries[] = [
                'key' => $key,
                'name' => (string) $activeCore->name,
                'core_revision_id' => (int) $activeCore->getKey(),
                'is_active' => (bool) $activeCore->is_active,
                'updated_at' => $activeCore->updated_at?->toIso8601String(),
                'expires_at' => $activeCore->expires_at?->toIso8601String(),
                'expiry_status' => IndustryContextExpiry::status($activeCore->expires_at),
                'types' => $types,
                'sites' => $siteList,
            ];
        }

        $unbound = [];
        $boundUnconfirmed = [];
        $boundMissingCore = [];
        $step0Ready = [];
        foreach ($siteIds as $sid) {
            $row = $this->siteRow($sid, ($bindings[$sid] ?? '') !== '' ? $bindings[$sid] : null);
            $state = (string) (($row['step0']['state'] ?? ''));
            if (($bindings[$sid] ?? '') === '') {
                $unbound[] = $row;
            } elseif ($state === 'confirmed') {
                $step0Ready[] = $row;
            } elseif ($state === 'bound_missing_core') {
                $boundMissingCore[] = $row;
            } else {
                $boundUnconfirmed[] = $row;
            }
        }

        return [
            'industries' => $industries,
            'unbound_sites' => $unbound,
            'bound_unconfirmed_sites' => $boundUnconfirmed,
            'bound_missing_core_sites' => $boundMissingCore,
            'step0_ready_sites' => $step0Ready,
            'effective_site_ids' => $siteIds,
            'site_count' => count($siteIds),
            'unbound_count' => count($unbound),
            'bound_count' => count($siteIds) - count($unbound),
            'bound_unconfirmed_count' => count($boundUnconfirmed),
            'bound_missing_core_count' => count($boundMissingCore),
            'step0_ready_count' => count($step0Ready),
            // Connection exclude/include only narrows account-owner sites; it never widens to other user_id.
            'scope_note' => 'effective = account-owner sites ∩ connection rule (exclude removes listed ids; include may pin one site)',
        ];
    }

    /**
     * Compact site facts for Agent Auto Group (no keyword survey).
     *
     * @param  list<int>  $siteIds
     * @return array{items: list<array<string, mixed>>}
     */
    public function siteSummaries(array $siteIds): array
    {
        $items = [];
        foreach (array_values(array_unique(array_map('intval', $siteIds))) as $siteId) {
            if ($siteId <= 0) {
                continue;
            }
            $site = Site::query()->find($siteId);
            try {
                $ctx = $this->siteContext->compose($siteId);
            } catch (Throwable) {
                $ctx = [];
            }
            $existing = $this->bindingKey($siteId);
            $step0 = $this->siteStatus($siteId);
            $items[] = [
                'site_id' => $siteId,
                'site_ref' => 'site:'.$siteId,
                // Always prefer live Site row so Auto Group still works when compose fails.
                'domain' => $site?->domain ?? ($ctx['identity']['domain'] ?? null),
                'status' => $site?->status,
                'company' => $ctx['company'] ?? null,
                'short_description' => $ctx['short_description'] ?? null,
                'website_type' => $ctx['website_type'] ?? null,
                'website_type_label' => $ctx['website_type_label'] ?? null,
                'primary_language' => $ctx['primary_language'] ?? null,
                'industry_context_key' => $existing !== '' ? $existing : ($ctx['identity']['industry_context_key'] ?? null),
                // Stale meta key without active Core is invalid — Auto Group must still regroup these sites.
                'binding_valid' => in_array(($step0['state'] ?? ''), ['confirmed', 'bound_unconfirmed'], true),
                'binding_issue' => ($step0['state'] ?? '') === 'bound_missing_core'
                    ? 'bound_missing_core'
                    : (($step0['ready'] ?? false) ? null : ($step0['state'] ?? null)),
                'important_pages_total' => (int) ($ctx['important_pages']['total'] ?? 0),
                'domain_link_list_total' => (int) ($ctx['domain_link_list']['total'] ?? 0),
                'verified_product_cat_total' => (int) ($ctx['verified_product_cats']['total'] ?? 0),
                'topics_total' => (int) ($ctx['topics']['total'] ?? 0),
                'step0' => $step0,
            ];
        }

        return ['items' => $items];
    }

    /** @return array<string, mixed> */
    public function siteStatus(int $siteId): array
    {
        $key = $this->bindingKey($siteId);
        $active = $key !== '' ? $this->manager->active($key, IndustryContextProfile::TYPE_CORE) : null;
        $row = Schema::connection(self::C)->hasTable('seo_site_foundations')
            ? DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->first()
            : null;
        $state = $row ? trim((string) ($row->industry_init_state ?? '')) : '';
        $confirmed = $state === 'confirmed'
            && $active !== null
            && $key !== ''
            && (string) ($row->industry_context_key ?? '') === $key
            && (int) ($row->industry_core_revision_id ?? 0) === (int) $active->getKey();

        // Binding to an active Core without explicit Step 0 confirm is not enough for new Step 1.
        $ready = $confirmed;

        return [
            'state' => $confirmed ? 'confirmed' : ($key !== '' && $active !== null ? 'bound_unconfirmed' : ($key !== '' ? 'bound_missing_core' : 'not_started')),
            'ready' => $ready,
            'industry_context_key' => $key !== '' ? $key : null,
            'core_revision_id' => $active?->getKey(),
            'core_name' => $active?->name,
            'confirmed_at' => $row->industry_confirmed_at ?? null,
            'can_start_strategy' => $ready,
            'reasons' => $ready ? [] : array_values(array_filter([
                $key === '' ? 'industry_binding_required' : null,
                $key !== '' && $active === null ? 'industry_core_inactive' : null,
                $key !== '' && $active !== null && ! $confirmed ? 'industry_manager_confirm_required' : null,
            ])),
        ];
    }

    public function assertReadyForStrategy(int $siteId): void
    {
        $status = $this->siteStatus($siteId);
        if (! ($status['ready'] ?? false)) {
            throw new RuntimeException(
                'INDUSTRY_CONTEXT_REQUIRED: Hoàn tất Step 0 — Industry Context (bind + xác nhận Manager) trước khi Generate/Xác nhận định hướng.',
                423,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @return array<string, mixed>
     */
    public function saveGroupProposal(array $proposal, int $actorId): array
    {
        $this->assertProposalsReady();
        $normalized = $this->normalizeProposal($proposal);
        $id = DB::connection(self::C)->table('seo_industry_group_proposals')->insertGetId([
            'actor_id' => $actorId,
            'status' => 'draft',
            'proposal_json' => json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'confirmed_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['proposal_id' => (int) $id, 'status' => 'draft', 'proposal' => $normalized, 'bound' => false];
    }

    /** @return array<string, mixed>|null */
    public function latestGroupProposal(): ?array
    {
        if (! self::proposalsReady()) {
            return null;
        }
        $row = DB::connection(self::C)->table('seo_industry_group_proposals')->orderByDesc('id')->first();
        if (! $row) {
            return null;
        }

        return [
            'proposal_id' => (int) $row->id,
            'status' => (string) $row->status,
            'actor_id' => (int) $row->actor_id,
            'proposal' => json_decode((string) $row->proposal_json, true) ?: [],
            'confirmed_at' => $row->confirmed_at,
            'created_at' => $row->created_at,
        ];
    }

    /**
     * Manager confirm Auto Group. Applies bindings for reuse groups only. Never auto-confirms Step 0.
     *
     * @param  list<int>  $allowedSiteIds
     * @return array<string, mixed>
     */
    public function confirmGroupProposal(int $proposalId, int $actorId, array $allowedSiteIds): array
    {
        $this->assertProposalsReady();
        $row = DB::connection(self::C)->table('seo_industry_group_proposals')->where('id', $proposalId)->first();
        if (! $row) {
            throw new InvalidArgumentException('INDUSTRY_GROUP_NOT_FOUND: Auto Group proposal not found.');
        }
        if ((string) $row->status === 'confirmed') {
            throw new InvalidArgumentException('INDUSTRY_GROUP_ALREADY_CONFIRMED: Proposal already confirmed.');
        }
        $proposal = $this->normalizeProposal(json_decode((string) $row->proposal_json, true) ?: []);
        $allowed = array_fill_keys(array_map('intval', $allowedSiteIds), true);
        $bound = [];
        $pendingCreate = [];

        foreach ($proposal['groups'] as $group) {
            $siteIds = array_values(array_filter(
                array_map('intval', $group['site_ids'] ?? []),
                static fn (int $id): bool => isset($allowed[$id]),
            ));
            $action = (string) ($group['key_action'] ?? 'reuse');
            $key = (string) ($group['key'] ?? '');
            if ($action === 'reuse' || ($action === 'create' && $this->manager->active($key, IndustryContextProfile::TYPE_CORE) !== null)) {
                if ($key === '') {
                    throw new InvalidArgumentException('INDUSTRY_GROUP_KEY_REQUIRED: Reuse group needs industry key.');
                }
                if ($this->manager->active($key, IndustryContextProfile::TYPE_CORE) === null) {
                    throw new InvalidArgumentException("INDUSTRY_CORE_MISSING: No active Core for key [{$key}].");
                }
                foreach ($siteIds as $siteId) {
                    $this->bindSite($siteId, $key);
                    $bound[] = ['site_id' => $siteId, 'key' => $key];
                }
            } else {
                $pendingCreate[] = [
                    'name' => (string) ($group['name'] ?? ''),
                    'key' => $key !== '' ? $key : Str::slug((string) ($group['name'] ?? '')),
                    'site_ids' => $siteIds,
                    'scope_notes' => (string) ($group['scope_notes'] ?? ''),
                ];
            }
        }

        DB::connection(self::C)->table('seo_industry_group_proposals')->where('id', $proposalId)->update([
            'status' => 'confirmed',
            'confirmed_at' => now(),
            'proposal_json' => json_encode($proposal + [
                'apply' => ['bound' => $bound, 'pending_create' => $pendingCreate, 'actor_id' => $actorId],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'updated_at' => now(),
        ]);

        return [
            'proposal_id' => $proposalId,
            'status' => 'confirmed',
            'bound' => $bound,
            'pending_create' => $pendingCreate,
            'step0_auto_confirmed' => false,
        ];
    }

    public function bindSite(int $siteId, string $key): void
    {
        $key = trim($key);
        if ($key === '' || ! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $key)) {
            throw new InvalidArgumentException('INDUSTRY_KEY_INVALID: Industry key must be kebab-case.');
        }
        $site = Site::query()->find($siteId);
        if (! $site instanceof Site) {
            throw new InvalidArgumentException('SITE_NOT_FOUND: Website not found.');
        }
        $site->metas()->updateOrCreate(
            ['meta_key' => 'seo_industry_context_key'],
            ['meta_value' => $key],
        );
        if (Schema::connection(self::C)->hasTable('seo_site_foundations')) {
            DB::connection(self::C)->table('seo_site_foundations')->insertOrIgnore([
                'site_id' => $siteId, 'state' => 'not_started', 'created_at' => now(), 'updated_at' => now(),
            ]);
            // Binding alone does not complete Step 0.
            DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->update([
                'industry_context_key' => $key,
                'industry_init_state' => 'awaiting_confirm',
                'industry_core_revision_id' => null,
                'industry_confirmed_at' => null,
                'updated_at' => now(),
            ]);
        }
    }

    /** Manager confirms Step 0 for a site after reviewing active Industry Context. */
    public function confirmSite(int $siteId, int $actorId): array
    {
        $key = $this->bindingKey($siteId);
        if ($key === '') {
            throw new InvalidArgumentException('INDUSTRY_BINDING_REQUIRED: Bind website to an Industry Context first.');
        }
        $active = $this->manager->active($key, IndustryContextProfile::TYPE_CORE);
        if ($active === null) {
            throw new InvalidArgumentException("INDUSTRY_CORE_INACTIVE: Activate a Core revision for [{$key}] before confirming Step 0.");
        }
        if (! Schema::connection(self::C)->hasTable('seo_site_foundations')) {
            throw new RuntimeException('FOUNDATION_UNAVAILABLE: foundation tables are not migrated.', 409);
        }
        DB::connection(self::C)->table('seo_site_foundations')->insertOrIgnore([
            'site_id' => $siteId, 'state' => 'not_started', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->update([
            'industry_init_state' => 'confirmed',
            'industry_context_key' => $key,
            'industry_core_revision_id' => (int) $active->getKey(),
            'industry_confirmed_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->siteStatus($siteId) + ['actor_id' => $actorId];
    }

    /** @return array<string, mixed> */
    public function getWorkspace(string $key): array
    {
        $key = trim($key);
        $core = $this->manager->active($key, IndustryContextProfile::TYPE_CORE)
            ?? IndustryContextProfile::query()->where('key', $key)->where('type', IndustryContextProfile::TYPE_CORE)->orderByDesc('id')->first();
        if ($core === null) {
            throw new InvalidArgumentException("INDUSTRY_NOT_FOUND: Industry Context [{$key}] not found.");
        }
        $branches = [];
        foreach ([IndustryContextProfile::TYPE_CORE, IndustryContextProfile::TYPE_DISCOVERY, IndustryContextProfile::TYPE_BREAKOUT, IndustryContextProfile::TYPE_MATCH] as $type) {
            $revs = $this->manager->revisions($key, $type);
            $branches[$type] = [
                'active_id' => $this->manager->active($key, $type)?->getKey(),
                'revisions' => $revs->map(function (IndustryContextProfile $p) use ($type): array {
                    return [
                        'id' => (int) $p->getKey(),
                        'is_active' => (bool) $p->is_active,
                        'updated_at' => $p->updated_at?->toIso8601String(),
                        'expires_at' => $p->expires_at?->toIso8601String(),
                        'expiry_status' => IndustryContextExpiry::status($p->expires_at),
                        'stale' => $type === IndustryContextProfile::TYPE_CORE ? false : $this->manager->isStale($p),
                        'context' => $p->context_json,
                    ];
                })->all(),
            ];
        }

        return [
            'key' => $key,
            'name' => (string) $core->name,
            'branches' => $branches,
        ];
    }

    /**
     * Persist Agent/API generated JSON without calling a provider here.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function persistGenerated(string $type, string $key, string $name, array $context, ?string $expiryPreset = null, mixed $expiresAtCustom = null, bool $activate = false): array
    {
        $type = trim($type);
        $key = trim($key) !== '' ? trim($key) : Str::slug($name);
        $expiresAt = IndustryContextExpiry::resolve(
            $expiryPreset ?? ($type === IndustryContextProfile::TYPE_MATCH ? 'never' : '6_months'),
            $expiresAtCustom,
        );

        if ($type === IndustryContextProfile::TYPE_CORE) {
            IndustryContextSchema::assertValid($context);
            $existing = IndustryContextProfile::query()->where('key', $key)->where('type', IndustryContextProfile::TYPE_CORE)->exists();
            $profile = $existing
                ? $this->manager->createRevision(
                    $this->manager->active($key, IndustryContextProfile::TYPE_CORE)
                        ?? IndustryContextProfile::query()->where('key', $key)->where('type', IndustryContextProfile::TYPE_CORE)->orderByDesc('id')->firstOrFail(),
                    $context,
                    $name,
                    $expiresAt,
                )
                : $this->manager->createInitial($key, $name, $context, $expiresAt);
        } else {
            IndustryAuxiliarySchema::validatedOutput($type, $context);
            $profile = $this->manager->createAuxiliaryRevision($key, $type, $context, $expiresAt);
        }

        if ($activate) {
            $profile = $this->manager->activate($profile);
        }

        return [
            'key' => $profile->key,
            'type' => $profile->type,
            'revision_id' => (int) $profile->getKey(),
            'is_active' => (bool) $profile->is_active,
        ];
    }

    public function activateRevision(int $revisionId): array
    {
        $profile = IndustryContextProfile::query()->find($revisionId);
        if (! $profile instanceof IndustryContextProfile) {
            throw new InvalidArgumentException('INDUSTRY_REVISION_NOT_FOUND: Revision not found.');
        }
        $profile = $this->manager->activate($profile);

        return [
            'key' => $profile->key,
            'type' => $profile->type,
            'revision_id' => (int) $profile->getKey(),
            'is_active' => true,
        ];
    }

    /**
     * Compile generation prompt (no AI execution). Shared by API and Native paths.
     *
     * @return array{prompt: string, type: string}
     */
    public function compilePrompt(string $type, string $contextName, ?string $language = 'vi', ?string $market = null, ?string $notes = null, ?string $key = null): array
    {
        $service = app(IndustryContextGenerationService::class);
        $core = null;
        if ($type !== IndustryContextProfile::TYPE_CORE) {
            $lookup = $key !== null && $key !== '' ? $key : Str::slug($contextName);
            $active = $this->manager->active($lookup, IndustryContextProfile::TYPE_CORE);
            if ($active === null) {
                throw new InvalidArgumentException('INDUSTRY_CORE_REQUIRED: Active Core required for auxiliary generation.');
            }
            $core = (array) $active->context_json;
            $contextName = (string) ($active->name ?: $contextName);
        }
        $prompt = $service->compilePromptForType($type, $contextName, $language, $market, $core, $notes);

        return ['prompt' => $prompt, 'type' => $type];
    }

    /**
     * Optional generate path — uses the shared IndustryContextGenerationService (API or Native provider via Prompt hooks).
     * Must not be called by Cursor acceptance; Manager-triggered only.
     *
     * @return array<string, mixed>
     */
    public function generate(string $type, string $contextName, ?string $language = 'vi', ?string $market = null, ?string $notes = null, ?string $key = null, bool $persist = false, bool $activate = false): array
    {
        $service = app(IndustryContextGenerationService::class);
        $core = null;
        $name = trim($contextName);
        if ($type !== IndustryContextProfile::TYPE_CORE) {
            $lookup = $key !== null && trim($key) !== '' ? trim($key) : Str::slug($name);
            $active = $this->manager->active($lookup, IndustryContextProfile::TYPE_CORE);
            if ($active === null) {
                throw new InvalidArgumentException('INDUSTRY_CORE_REQUIRED: Active Core required for auxiliary generation.');
            }
            $core = (array) $active->context_json;
            $name = (string) $active->name;
            $key = $lookup;
        }
        $context = $service->generateForType($type, $name, $language, $market, $core, $notes);
        $out = ['type' => $type, 'context' => $context, 'persisted' => false];
        if ($persist) {
            $saved = $this->persistGenerated($type, (string) ($key ?? Str::slug($name)), $name, $context, activate: $activate);
            $out = $out + $saved + ['persisted' => true];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function payloadForSite(int $siteId, bool $compact = false): array
    {
        $key = $this->bindingKey($siteId);
        if ($key === '') {
            return ['available' => false, 'industry_context_key' => null];
        }
        $core = $this->manager->active($key, IndustryContextProfile::TYPE_CORE);
        if ($core === null) {
            return ['available' => false, 'industry_context_key' => $key, 'reason' => 'core_inactive'];
        }
        $payload = [
            'available' => true,
            'industry_context_key' => $key,
            'name' => $core->name,
            'core_revision_id' => (int) $core->getKey(),
            'core' => $compact ? $this->compactCore((array) $core->context_json) : $core->context_json,
            'discovery' => $this->manager->active($key, IndustryContextProfile::TYPE_DISCOVERY)?->context_json,
            'breakout' => $this->manager->active($key, IndustryContextProfile::TYPE_BREAKOUT)?->context_json,
            'match' => $this->manager->active($key, IndustryContextProfile::TYPE_MATCH)?->context_json,
            'step0' => $this->siteStatus($siteId),
        ];

        return $payload;
    }

    /** @param  array<string, mixed>  $context @return array<string, mixed> */
    private function compactCore(array $context): array
    {
        return [
            'schema_version' => $context['schema_version'] ?? IndustryContextSchema::VERSION,
            'identity' => $context['identity'] ?? [],
            'industry_taxonomy' => $context['industry_taxonomy'] ?? [],
            'business' => $context['business'] ?? [],
            'audiences' => array_slice(array_values((array) ($context['audiences'] ?? [])), 0, 12),
            'offerings' => $context['offerings'] ?? [],
            'customer_needs' => $context['customer_needs'] ?? [],
            'content_universe' => $context['content_universe'] ?? [],
            'content_boundaries' => $context['content_boundaries'] ?? [],
            'search_behavior' => $context['search_behavior'] ?? [],
        ];
    }

    private function bindingKey(int $siteId): string
    {
        $site = Site::query()->find($siteId);

        return $site instanceof Site ? trim((string) $site->getMeta('seo_industry_context_key')) : '';
    }

    /**
     * @param  list<int>  $siteIds
     * @return array<int, string>
     */
    private function bindingsForSites(array $siteIds): array
    {
        $out = [];
        foreach ($siteIds as $siteId) {
            $out[$siteId] = $this->bindingKey($siteId);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function siteRow(int $siteId, ?string $key): array
    {
        $site = Site::query()->find($siteId);

        return [
            'site_id' => $siteId,
            'site_ref' => 'site:'.$siteId,
            'domain' => $site?->domain,
            'industry_context_key' => $key,
            'step0' => $this->siteStatus($siteId),
        ];
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @return array{groups: list<array<string, mixed>>, ungrouped_site_ids: list<int>, notes: ?string}
     */
    private function normalizeProposal(array $proposal): array
    {
        $groups = [];
        foreach (array_values((array) ($proposal['groups'] ?? [])) as $g) {
            if (! is_array($g)) {
                continue;
            }
            $name = trim((string) ($g['name'] ?? ''));
            $key = trim((string) ($g['key'] ?? ''));
            if ($key === '' && $name !== '') {
                $key = Str::slug($name);
            }
            $siteIds = array_values(array_unique(array_filter(array_map('intval', (array) ($g['site_ids'] ?? [])), static fn (int $id): bool => $id > 0)));
            if ($name === '' || $siteIds === []) {
                continue;
            }
            $action = (string) ($g['key_action'] ?? (($g['use_existing'] ?? false) ? 'reuse' : 'create'));
            if (! in_array($action, ['reuse', 'create'], true)) {
                $action = 'create';
            }
            $groups[] = [
                'name' => $name,
                'key' => $key,
                'key_action' => $action,
                'scope_notes' => trim((string) ($g['scope_notes'] ?? $g['scope'] ?? '')),
                'site_ids' => $siteIds,
                'reasons' => array_values(array_filter(array_map('strval', (array) ($g['reasons'] ?? [])))),
                'differences' => array_values(array_filter(array_map('strval', (array) ($g['differences'] ?? [])))),
                'use_existing' => $action === 'reuse',
            ];
        }
        if ($groups === []) {
            throw new InvalidArgumentException('INDUSTRY_GROUP_EMPTY: Auto Group proposal needs at least one group with websites.');
        }

        return [
            'groups' => $groups,
            'ungrouped_site_ids' => array_values(array_unique(array_filter(array_map('intval', (array) ($proposal['ungrouped_site_ids'] ?? [])), static fn (int $id): bool => $id > 0))),
            'notes' => ($n = trim((string) ($proposal['notes'] ?? ''))) !== '' ? $n : null,
        ];
    }

    private function assertProposalsReady(): void
    {
        if (! self::proposalsReady()) {
            throw new RuntimeException('INDUSTRY_PROPOSALS_UNAVAILABLE: seo_industry_group_proposals is not migrated.', 409);
        }
    }
}
