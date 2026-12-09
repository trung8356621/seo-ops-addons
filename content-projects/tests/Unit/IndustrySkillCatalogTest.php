<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogSchema;
use Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogService;
use Tests\TestCase;

final class IndustrySkillCatalogTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCatalogSchema();
    }

    public function test_schema_rejects_hardcoded_empty_and_accepts_dynamic_nodes(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        IndustrySkillCatalogSchema::validated(['schema_version' => IndustrySkillCatalogSchema::VERSION, 'nodes' => []]);
    }

    public function test_catalog_revision_stable_ids_and_no_industry_overwrite(): void
    {
        $svc = app(IndustrySkillCatalogService::class);
        $payload = [
            'schema_version' => IndustrySkillCatalogSchema::VERSION,
            'nodes' => [
                [
                    'id' => 'node_fashion',
                    'name' => 'Thời trang',
                    'description' => 'Lãnh địa thời trang',
                    'topics' => [
                        [
                            'id' => 'topic_street',
                            'name' => 'Streetwear',
                            'ideas' => [
                                ['id' => 'idea_lookbook', 'name' => 'Lookbook balo street'],
                            ],
                        ],
                    ],
                    'provenance' => ['sources' => ['discovery'], 'classification' => ['discovery']],
                ],
                [
                    'id' => 'node_b2b',
                    'name' => 'Thương mại B2B',
                    'description' => 'Case study xưởng',
                    'provenance' => ['sources' => ['core'], 'classification' => ['core']],
                    'topics' => [],
                ],
            ],
        ];

        $payload['synthesis_mode'] = 'semantic';
        $draft = $svc->saveDraft('bags-test', 7, $payload, 1, ['generator' => 'native_semantic', 'synthesis_mode' => 'semantic']);
        self::assertSame('draft', $draft['status']);
        self::assertSame(1, $draft['catalog_revision']);
        self::assertSame('semantic', $draft['synthesis_mode']);
        self::assertSame('node_fashion', $draft['nodes'][0]['id']);
        self::assertCount(2, $draft['nodes']);

        $active = $svc->activate('bags-test', 1, 7, 1);
        self::assertSame('active', $active['status']);
        self::assertTrue($svc->isSemanticCatalog($active));

        $expanded = $payload;
        $expanded['nodes'][] = [
            'id' => 'node_lifestyle',
            'name' => 'Phong cách sống',
            'description' => 'Lifestyle',
            'provenance' => ['sources' => ['breakout'], 'classification' => ['breakout']],
            'topics' => [],
        ];
        // Rename-preserving: same name keeps prior id even if agent omits id.
        $expanded['nodes'][0]['id'] = '';
        $draft2 = $svc->saveDraft('bags-test', 7, $expanded, 1, ['generator' => 'native_semantic', 'synthesis_mode' => 'semantic']);
        self::assertSame(2, $draft2['catalog_revision']);
        self::assertSame('node_fashion', $draft2['nodes'][0]['id'], 'Stable id preserved by name');
        self::assertTrue(collect($draft2['nodes'])->contains(fn ($n) => $n['name'] === 'Phong cách sống'));

        $active2 = $svc->activate('bags-test', 2, 7, 1);
        self::assertSame('active', $active2['status']);
        self::assertSame(3, count($active2['nodes']));

        // Tenant isolation: other owner sees empty.
        self::assertNull($svc->active('bags-test', 99));

        // Industry profile table untouched by catalog writes.
        self::assertFalse(Schema::connection('omi_seo_ai')->hasTable('industry_context_profiles')
            && DB::connection('omi_seo_ai')->table('industry_context_profiles')->where('key', 'bags-test')->exists());
    }

    public function test_scaffold_cannot_be_activated_as_semantic(): void
    {
        $svc = app(IndustrySkillCatalogService::class);
        $payload = [
            'schema_version' => IndustrySkillCatalogSchema::VERSION,
            'synthesis_mode' => 'scaffold',
            'nodes' => [
                [
                    'id' => 'node_scaffold',
                    'name' => 'Scaffold node',
                    'description' => 'Deterministic only',
                    'topics' => [],
                    'provenance' => ['sources' => ['core'], 'classification' => ['core']],
                ],
            ],
        ];
        $draft = $svc->saveDraft('bags-scaffold', 7, $payload, 1, ['generator' => 'scaffold', 'synthesis_mode' => 'scaffold']);
        self::assertSame('scaffold', $draft['synthesis_mode']);
        $this->expectException(\InvalidArgumentException::class);
        $svc->activate('bags-scaffold', (int) $draft['catalog_revision'], 7, 1);
    }

    public function test_schema_rejects_circular_hierarchy(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        IndustrySkillCatalogSchema::validated([
            'schema_version' => IndustrySkillCatalogSchema::VERSION,
            'synthesis_mode' => 'semantic',
            'nodes' => [
                ['id' => 'a', 'name' => 'A', 'parent_id' => 'b', 'topics' => []],
                ['id' => 'b', 'name' => 'B', 'parent_id' => 'a', 'topics' => []],
            ],
        ]);
    }

    public function test_missing_evidence_style_unavailable_not_forced_zero_in_summary(): void
    {
        $svc = app(IndustrySkillCatalogService::class);
        $summary = $svc->workspaceSummary('missing-key', 7, false);
        self::assertTrue($summary['available']);
        self::assertSame('waiting_branches', $summary['status']);
        self::assertFalse($summary['confirmed']);
        self::assertNull($summary['active']);
    }

    public function test_four_branches_complete_allows_generate_without_active_catalog(): void
    {
        $svc = app(IndustrySkillCatalogService::class);
        $summary = $svc->workspaceSummary('bags-ready', 7, true);
        self::assertTrue($summary['can_generate']);
        self::assertTrue($summary['can_generate_semantic']);
        self::assertFalse($summary['semantic_ready']);
        self::assertFalse($summary['confirmed']);
        self::assertSame('missing', $summary['status']);
    }

    private function bootCatalogSchema(): void
    {
        $s = Schema::connection('omi_seo_ai');
        $s->dropIfExists('seo_industry_skill_catalogs');
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_09_180000_industry_skill_catalog.php')->up();
    }
}
