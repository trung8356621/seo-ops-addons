<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use App\Models\IndustryContextProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Derived Skill Node Catalog for an Industry (shared across member websites).
 * Does not mutate Core/Discovery/Breakout/Match revisions.
 */
final class IndustrySkillCatalogService
{
    private const C = 'omi_seo_ai';

    public static function ready(): bool
    {
        return Schema::connection(self::C)->hasTable('seo_industry_skill_catalogs');
    }

    /** @return array<string, mixed>|null */
    public function active(string $industryKey, int $accountOwnerId): ?array
    {
        if (! self::ready() || $accountOwnerId <= 0) {
            return null;
        }
        $row = DB::connection(self::C)->table('seo_industry_skill_catalogs')
            ->where('industry_context_key', $industryKey)
            ->where('account_owner_id', $accountOwnerId)
            ->where('status', 'active')
            ->orderByDesc('catalog_revision')
            ->first();

        return $row ? $this->present($row) : null;
    }

    /** @return array<string, mixed>|null */
    public function draft(string $industryKey, int $accountOwnerId): ?array
    {
        if (! self::ready() || $accountOwnerId <= 0) {
            return null;
        }
        $row = DB::connection(self::C)->table('seo_industry_skill_catalogs')
            ->where('industry_context_key', $industryKey)
            ->where('account_owner_id', $accountOwnerId)
            ->where('status', 'draft')
            ->orderByDesc('catalog_revision')
            ->first();

        return $row ? $this->present($row) : null;
    }

    /**
     * Workspace summary: active + draft + whether Step 0 four-branch set can seed a catalog.
     *
     * @return array<string, mixed>
     */
    public function workspaceSummary(string $industryKey, int $accountOwnerId, bool $fourBranchesComplete): array
    {
        if (! self::ready()) {
            return [
                'available' => false,
                'reason' => 'not_migrated',
                'active' => null,
                'draft' => null,
                'can_generate' => false,
                'required_for_strategy' => false,
            ];
        }
        $active = $this->active($industryKey, $accountOwnerId);
        $draft = $this->draft($industryKey, $accountOwnerId);
        $activeSemantic = $active !== null && $this->isSemanticCatalog($active);
        $draftSemantic = $draft !== null && $this->isSemanticCatalog($draft);
        $draftScaffold = $draft !== null && ! $draftSemantic;
        $status = 'waiting_branches';
        if ($activeSemantic) {
            $status = 'semantic_active';
        } elseif ($draftSemantic) {
            $status = 'semantic_draft';
        } elseif ($draftScaffold) {
            $status = 'scaffold_draft';
        } elseif ($fourBranchesComplete) {
            $status = 'missing';
        }

        return [
            'available' => true,
            'active' => $active,
            'draft' => $draft,
            'can_generate' => $fourBranchesComplete,
            'can_generate_semantic' => $fourBranchesComplete,
            'can_activate' => $draftSemantic,
            'confirmed' => $activeSemantic,
            'semantic_ready' => $activeSemantic,
            'scaffold_only' => ($draftScaffold || ($active !== null && ! $activeSemantic)) && ! $activeSemantic,
            'required_for_strategy' => true,
            'status' => $status,
            'synthesis_mode_active' => $active !== null ? ($this->isSemanticCatalog($active) ? 'semantic' : 'scaffold') : null,
            'synthesis_mode_draft' => $draft !== null ? ($draftSemantic ? 'semantic' : 'scaffold') : null,
        ];
    }

    /** @param array<string, mixed> $catalog */
    public function isSemanticCatalog(array $catalog): bool
    {
        if (($catalog['synthesis_mode'] ?? null) === 'semantic') {
            return true;
        }

        return IndustrySkillCatalogSchema::isSemanticProvenance(
            is_array($catalog['provenance'] ?? null) ? $catalog['provenance'] : null
        );
    }

    public function assertSemanticReady(string $industryKey, int $accountOwnerId): void
    {
        $active = $this->active($industryKey, $accountOwnerId);
        if ($active === null || ! $this->isSemanticCatalog($active)) {
            throw new \RuntimeException(
                'SKILL_CATALOG_SEMANTIC_REQUIRED: Cần Skill Map ngành (semantic Catalog) đã được Manager xác nhận trước khi Generate Master Strategy Directions. Scaffold deterministic chưa đủ.',
                423,
            );
        }
    }

    /**
     * Persist a draft catalog revision from Agent output (or Manager-confirmed structure).
     *
     * @param  array<string, mixed>  $payload  {schema_version, nodes}
     * @param  array<string, mixed>  $provenance
     * @return array<string, mixed>
     */
    public function saveDraft(
        string $industryKey,
        int $accountOwnerId,
        array $payload,
        int $actorId,
        array $provenance = [],
        ?array $sourceRevisionIds = null,
    ): array {
        if (! self::ready()) {
            throw new InvalidArgumentException('SKILL_CATALOG_UNAVAILABLE: seo_industry_skill_catalogs is not migrated.');
        }
        if ($accountOwnerId <= 0) {
            throw new InvalidArgumentException('SKILL_CATALOG_OWNER_REQUIRED: account_owner_id is required.');
        }
        $industryKey = trim($industryKey);
        if ($industryKey === '') {
            throw new InvalidArgumentException('SKILL_CATALOG_KEY_REQUIRED: industry_context_key is required.');
        }

        return DB::connection(self::C)->transaction(function () use ($industryKey, $accountOwnerId, $payload, $actorId, $provenance, $sourceRevisionIds): array {
            $db = DB::connection(self::C);
            $active = $this->active($industryKey, $accountOwnerId);
            $mode = strtolower(trim((string) ($payload['synthesis_mode'] ?? ($provenance['synthesis_mode'] ?? ''))));
            if ($mode === '' && IndustrySkillCatalogSchema::isSemanticProvenance($provenance)) {
                $mode = 'semantic';
            }
            if ($mode === '' && in_array(strtolower((string) ($provenance['generator'] ?? '')), ['scaffold', 'test', 'test-expand'], true)) {
                $mode = 'scaffold';
            }
            if ($mode !== '') {
                $payload['synthesis_mode'] = $mode;
                $provenance['synthesis_mode'] = $mode;
            }
            $nodes = IndustrySkillCatalogSchema::mergeStableIds(
                $payload,
                $active !== null ? ['schema_version' => $active['schema_version'], 'nodes' => $active['nodes'], 'synthesis_mode' => $active['synthesis_mode'] ?? null] : null,
            );
            $sources = is_array($sourceRevisionIds) ? $sourceRevisionIds : $this->resolveSourceRevisions($industryKey, $accountOwnerId);
            $fingerprint = $this->fingerprintSources($sources);

            $draft = $db->table('seo_industry_skill_catalogs')
                ->where('industry_context_key', $industryKey)
                ->where('account_owner_id', $accountOwnerId)
                ->where('status', 'draft')
                ->lockForUpdate()
                ->orderByDesc('catalog_revision')
                ->first();

            // Same catalog, built from the same industry data: nothing to decide, so no draft. Newer industry data still
            // needs a revision, because activating it is what clears "built from older data".
            if (! $draft && $active !== null && $this->isSemanticCatalog($active) && $this->isSemanticCatalog(['synthesis_mode' => $nodes['synthesis_mode'] ?? null, 'provenance' => $provenance])
                && ($active['industry_revision_fingerprint'] ?? null) === $fingerprint) {
                $hash = app(\App\IndustryContext\IndustryContextFingerprint::class);
                if ($hash->hash(IndustrySkillCatalogSchema::validated(['schema_version' => $active['schema_version'], 'nodes' => $active['nodes']])['nodes']) === $hash->hash($nodes['nodes'])) {
                    return $active + ['unchanged' => true];
                }
            }

            $values = [
                'schema_version' => IndustrySkillCatalogSchema::VERSION,
                'nodes_json' => json_encode($nodes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'provenance_json' => json_encode($this->normalizeProvenance($provenance, $sources), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'source_core_revision_id' => $sources['core'] ?? null,
                'source_discovery_revision_id' => $sources['discovery'] ?? null,
                'source_breakout_revision_id' => $sources['breakout'] ?? null,
                'source_match_revision_id' => $sources['match'] ?? null,
                'industry_revision_fingerprint' => $fingerprint,
                'updated_at' => now(),
            ];

            if ($draft) {
                $db->table('seo_industry_skill_catalogs')->where('id', $draft->id)->update($values);

                return $this->present($db->table('seo_industry_skill_catalogs')->where('id', $draft->id)->first());
            }

            $revision = (int) $db->table('seo_industry_skill_catalogs')
                ->where('industry_context_key', $industryKey)
                ->where('account_owner_id', $accountOwnerId)
                ->max('catalog_revision') + 1;

            $id = $db->table('seo_industry_skill_catalogs')->insertGetId($values + [
                'industry_context_key' => $industryKey,
                'account_owner_id' => $accountOwnerId,
                'catalog_revision' => $revision,
                'status' => 'draft',
                'created_by' => $actorId,
                'created_at' => now(),
            ]);

            return $this->present($db->table('seo_industry_skill_catalogs')->where('id', $id)->first());
        });
    }

    /** @return array<string, mixed> */
    public function activate(string $industryKey, int $catalogRevision, int $accountOwnerId, int $actorId): array
    {
        if (! self::ready()) {
            throw new InvalidArgumentException('SKILL_CATALOG_UNAVAILABLE: seo_industry_skill_catalogs is not migrated.');
        }

        return DB::connection(self::C)->transaction(function () use ($industryKey, $catalogRevision, $accountOwnerId, $actorId): array {
            $db = DB::connection(self::C);
            $row = $db->table('seo_industry_skill_catalogs')
                ->where('industry_context_key', $industryKey)
                ->where('account_owner_id', $accountOwnerId)
                ->where('catalog_revision', $catalogRevision)
                ->lockForUpdate()
                ->first();
            if (! $row) {
                throw new InvalidArgumentException('SKILL_CATALOG_NOT_FOUND: revision not found for this industry/owner.');
            }
            if ((string) $row->status === 'active') {
                return $this->present($row);
            }
            if ((string) $row->status !== 'draft') {
                throw new InvalidArgumentException('SKILL_CATALOG_NOT_DRAFT: only a draft catalog can be activated.');
            }
            $nodes = IndustrySkillCatalogSchema::validated(json_decode((string) $row->nodes_json, true) ?: []);
            // KF P3 / QĐ-1, QĐ-6: a new revision may not drop a Catalog Topic that carries Canonical Tags.
            app(RangeTagService::class)->assertCatalogKeepsTaggedTopics($industryKey, $accountOwnerId, $nodes['nodes']);
            $provenance = $row->provenance_json ? (json_decode((string) $row->provenance_json, true) ?: []) : [];
            $presented = [
                'synthesis_mode' => $nodes['synthesis_mode'] ?? null,
                'provenance' => $provenance,
                'nodes' => $nodes['nodes'],
            ];
            if (! $this->isSemanticCatalog($presented)) {
                throw new InvalidArgumentException(
                    'SKILL_CATALOG_SCAFFOLD_NOT_ACTIVATABLE: Deterministic scaffold chưa phải Skill Map semantic. Generate semantic Catalog rồi mới xác nhận.'
                );
            }

            $db->table('seo_industry_skill_catalogs')
                ->where('industry_context_key', $industryKey)
                ->where('account_owner_id', $accountOwnerId)
                ->where('status', 'active')
                ->update(['status' => 'superseded', 'updated_at' => now()]);

            $db->table('seo_industry_skill_catalogs')->where('id', $row->id)->update([
                'status' => 'active',
                'activated_by' => $actorId,
                'activated_at' => now(),
                'updated_at' => now(),
            ]);

            return $this->present($db->table('seo_industry_skill_catalogs')->where('id', $row->id)->first());
        });
    }

    /**
     * Compile shared semantic generation prompt (no AI execution).
     *
     * @return array{prompt: string, schema_version: string, synthesis_mode: string, industry_context_key: string, source_revisions: array<string, mixed>}
     */
    public function compileSemanticPrompt(string $industryKey, int $accountOwnerId, ?string $notes = null, ?string $language = 'vi'): array
    {
        $compiler = app(IndustrySkillCatalogPromptCompiler::class);
        $payload = $compiler->payloadFromIndustry($industryKey, $accountOwnerId, $notes, $language);

        return $compiler->compile($payload);
    }

    /**
     * Deterministic scaffold from active Industry branches (no Provider). Used for tests and Manager preview seeds.
     * Agent generation should replace this with semantic synthesis; IDs remain stable across revisions.
     *
     * @return array{schema_version: string, nodes: list<array<string, mixed>>}
     */
    public function scaffoldFromIndustry(string $industryKey, int $accountOwnerId): array
    {
        $manager = app(\App\IndustryContext\IndustryContextProfileManager::class);
        $core = $manager->active($industryKey, IndustryContextProfile::TYPE_CORE, $accountOwnerId);
        $discovery = $manager->active($industryKey, IndustryContextProfile::TYPE_DISCOVERY, $accountOwnerId);
        $breakout = $manager->active($industryKey, IndustryContextProfile::TYPE_BREAKOUT, $accountOwnerId);
        if ($core === null || $discovery === null || $breakout === null) {
            throw new InvalidArgumentException('SKILL_CATALOG_BRANCHES_INCOMPLETE: Core, Discovery and Breakout must be active.');
        }

        $buckets = [];
        $coreJson = is_array($core->context_json) ? $core->context_json : [];
        foreach (['offerings', 'audiences', 'content_universe', 'customer_needs', 'business'] as $group) {
            $label = match ($group) {
                'offerings' => 'Sản phẩm & dịch vụ',
                'audiences' => 'Đối tượng',
                'content_universe' => 'Vũ trụ nội dung',
                'customer_needs' => 'Nhu cầu khách hàng',
                default => 'Doanh nghiệp & chuyên môn',
            };
            $buckets[$group] = [
                'id' => 'node_'.$group,
                'name' => $label,
                'description' => 'Lãnh địa nội dung suy ra từ Core group '.$group.'.',
                'parent_id' => null,
                'status' => 'active',
                'knowledge_refs' => ['core:'.$group],
                'provenance' => ['sources' => ['core'], 'refs' => ['core:'.$group], 'classification' => ['core']],
                'topics' => $this->topicsFromValue($coreJson[$group] ?? null, 'core:'.$group),
            ];
        }

        foreach ([
            'discovery' => [$discovery, 'Discovery'],
            'breakout' => [$breakout, 'Breakout'],
        ] as $type => [$profile, $label]) {
            $items = is_array($profile->context_json['items'] ?? null) ? $profile->context_json['items'] : [];
            $nodeId = 'node_'.$type.'_expansion';
            $topics = [];
            foreach (array_slice($items, 0, 40) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $tName = trim((string) ($item['topic'] ?? $item['id'] ?? ''));
                if ($tName === '') {
                    continue;
                }
                $topics[] = [
                    'id' => '',
                    'name' => $tName,
                    'description' => mb_substr(trim((string) ($item['rationale'] ?? $item['bridge'] ?? '')), 0, 1000),
                    'status' => 'active',
                    'knowledge_refs' => [$type.':'.($item['id'] ?? $tName)],
                    'ideas' => [[
                        'id' => '',
                        'name' => $tName,
                        'description' => mb_substr(trim((string) ($item['content_angle'] ?? '')), 0, 1000),
                        'status' => 'active',
                        'knowledge_refs' => [$type.':'.($item['id'] ?? $tName)],
                    ]],
                ];
            }
            $buckets[$type] = [
                'id' => $nodeId,
                'name' => $label,
                'description' => 'Lãnh địa mở rộng từ nhánh '.$label.'.',
                'parent_id' => null,
                'status' => 'active',
                'knowledge_refs' => [$type],
                'provenance' => [
                    'sources' => [$type],
                    'refs' => [$type],
                    'classification' => [$type === 'discovery' ? 'discovery' : 'breakout'],
                ],
                'topics' => $topics,
            ];
        }

        return IndustrySkillCatalogSchema::validated([
            'schema_version' => IndustrySkillCatalogSchema::VERSION,
            'synthesis_mode' => 'scaffold',
            'nodes' => array_values($buckets),
        ]);
    }

    /** @return array{core:?int,discovery:?int,breakout:?int,match:?int} */
    private function resolveSourceRevisions(string $industryKey, int $accountOwnerId): array
    {
        $empty = ['core' => null, 'discovery' => null, 'breakout' => null, 'match' => null];
        try {
            $conn = (new IndustryContextProfile)->getConnectionName() ?: config('database.default');
            if (! Schema::connection($conn)->hasTable('industry_context_profiles')) {
                return $empty;
            }
            $manager = app(\App\IndustryContext\IndustryContextProfileManager::class);

            return [
                'core' => $manager->active($industryKey, IndustryContextProfile::TYPE_CORE, $accountOwnerId)?->getKey(),
                'discovery' => $manager->active($industryKey, IndustryContextProfile::TYPE_DISCOVERY, $accountOwnerId)?->getKey(),
                'breakout' => $manager->active($industryKey, IndustryContextProfile::TYPE_BREAKOUT, $accountOwnerId)?->getKey(),
                'match' => $manager->active($industryKey, IndustryContextProfile::TYPE_MATCH, $accountOwnerId)?->getKey(),
            ];
        } catch (\Throwable) {
            return $empty;
        }
    }

    /** @param array{core:?int,discovery:?int,breakout:?int,match:?int} $sources */
    private function fingerprintSources(array $sources): string
    {
        return hash('sha256', json_encode([
            'core' => $sources['core'] ?? null,
            'discovery' => $sources['discovery'] ?? null,
            'breakout' => $sources['breakout'] ?? null,
            'match' => $sources['match'] ?? null,
        ], JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param  array<string, mixed>  $provenance
     * @param  array{core:?int,discovery:?int,breakout:?int,match:?int}  $sources
     * @return array<string, mixed>
     */
    private function normalizeProvenance(array $provenance, array $sources): array
    {
        $generator = isset($provenance['generator']) ? mb_substr(trim((string) $provenance['generator']), 0, 64) : 'agent';
        $mode = strtolower(trim((string) ($provenance['synthesis_mode'] ?? '')));
        if ($mode === '' && IndustrySkillCatalogSchema::isSemanticProvenance(['generator' => $generator, 'synthesis_mode' => ''])) {
            $mode = 'semantic';
        }
        if ($mode === '' && in_array($generator, ['scaffold', 'test', 'test-expand'], true)) {
            $mode = 'scaffold';
        }

        return [
            'kind' => 'skill_node_catalog',
            'derived_from' => $sources,
            'synthesis_mode' => $mode !== '' ? $mode : null,
            'note' => isset($provenance['note']) ? mb_substr(trim((string) $provenance['note']), 0, 500) : null,
            'generator' => $generator,
        ];
    }

    /** @return array<string, mixed> */
    private function present(object $row): array
    {
        $nodes = json_decode((string) $row->nodes_json, true) ?: [];
        $validated = IndustrySkillCatalogSchema::validated(is_array($nodes) ? $nodes : ['schema_version' => IndustrySkillCatalogSchema::VERSION, 'nodes' => []]);
        $provenance = $row->provenance_json ? (json_decode((string) $row->provenance_json, true) ?: null) : null;
        $synthesisMode = (string) ($validated['synthesis_mode'] ?? '');
        if ($synthesisMode === '' && is_array($provenance)) {
            $synthesisMode = IndustrySkillCatalogSchema::isSemanticProvenance($provenance) ? 'semantic' : 'scaffold';
        }

        return [
            'id' => (int) $row->id,
            'industry_context_key' => (string) $row->industry_context_key,
            'account_owner_id' => (int) $row->account_owner_id,
            'catalog_revision' => (int) $row->catalog_revision,
            'schema_version' => (string) $row->schema_version,
            'status' => (string) $row->status,
            'synthesis_mode' => $synthesisMode !== '' ? $synthesisMode : null,
            'nodes' => $validated['nodes'],
            'node_count' => count($validated['nodes']),
            'provenance' => $provenance,
            'source_core_revision_id' => $row->source_core_revision_id !== null ? (int) $row->source_core_revision_id : null,
            'source_discovery_revision_id' => $row->source_discovery_revision_id !== null ? (int) $row->source_discovery_revision_id : null,
            'source_breakout_revision_id' => $row->source_breakout_revision_id !== null ? (int) $row->source_breakout_revision_id : null,
            'source_match_revision_id' => $row->source_match_revision_id !== null ? (int) $row->source_match_revision_id : null,
            'industry_revision_fingerprint' => $row->industry_revision_fingerprint,
            'created_by' => $row->created_by !== null ? (int) $row->created_by : null,
            'activated_by' => $row->activated_by !== null ? (int) $row->activated_by : null,
            'activated_at' => $row->activated_at,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function topicsFromValue(mixed $value, string $refPrefix): array
    {
        $topics = [];
        $walk = function ($node, string $path) use (&$walk, &$topics, $refPrefix): void {
            if (count($topics) >= 40) {
                return;
            }
            if (is_string($node) && trim($node) !== '') {
                $topics[] = [
                    'id' => '',
                    'name' => mb_substr(trim($node), 0, 200),
                    'description' => '',
                    'status' => 'active',
                    'knowledge_refs' => [$refPrefix.':'.$path],
                    'ideas' => [[
                        'id' => '',
                        'name' => mb_substr(trim($node), 0, 200),
                        'description' => '',
                        'status' => 'active',
                        'knowledge_refs' => [$refPrefix.':'.$path],
                    ]],
                ];

                return;
            }
            if (! is_array($node)) {
                return;
            }
            if (isset($node['name']) || isset($node['title']) || isset($node['label'])) {
                $name = trim((string) ($node['name'] ?? $node['title'] ?? $node['label'] ?? ''));
                if ($name !== '') {
                    $topics[] = [
                        'id' => '',
                        'name' => mb_substr($name, 0, 200),
                        'description' => mb_substr(trim((string) ($node['description'] ?? '')), 0, 1000),
                        'status' => 'active',
                        'knowledge_refs' => [$refPrefix.':'.$path],
                        'ideas' => [[
                            'id' => '',
                            'name' => mb_substr($name, 0, 200),
                            'description' => '',
                            'status' => 'active',
                            'knowledge_refs' => [$refPrefix.':'.$path],
                        ]],
                    ];
                }
            }
            foreach ($node as $k => $v) {
                $walk($v, $path.'/'.$k);
            }
        };
        $walk($value, 'root');

        return array_slice($topics, 0, 40);
    }
}
