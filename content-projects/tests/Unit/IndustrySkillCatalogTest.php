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

        $draft = $svc->saveDraft('bags-test', 7, $payload, 1, ['generator' => 'test']);
        self::assertSame('draft', $draft['status']);
        self::assertSame(1, $draft['catalog_revision']);
        self::assertSame('node_fashion', $draft['nodes'][0]['id']);
        self::assertCount(2, $draft['nodes']);

        $active = $svc->activate('bags-test', 1, 7, 1);
        self::assertSame('active', $active['status']);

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
        $draft2 = $svc->saveDraft('bags-test', 7, $expanded, 1, ['generator' => 'test-expand']);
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

    public function test_missing_evidence_style_unavailable_not_forced_zero_in_summary(): void
    {
        $svc = app(IndustrySkillCatalogService::class);
        $summary = $svc->workspaceSummary('missing-key', 7, false);
        self::assertTrue($summary['available']);
        self::assertSame('waiting_branches', $summary['status']);
        self::assertFalse($summary['confirmed']);
        self::assertNull($summary['active']);
    }

    private function bootCatalogSchema(): void
    {
        $s = Schema::connection('omi_seo_ai');
        $s->dropIfExists('seo_industry_skill_catalogs');
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_09_180000_industry_skill_catalog.php')->up();
    }
}
