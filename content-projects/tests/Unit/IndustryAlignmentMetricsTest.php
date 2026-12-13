<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Services\Foundation\IndustryAlignmentMetricsService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogSchema;
use Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogService;
use Tests\TestCase;

final class IndustryAlignmentMetricsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->bootSchemas();
    }

    public function test_idea_refs_no_longer_produce_coverage_and_alignment_stays(): void
    {
        $this->activateRun('run_1', 3);
        $catalogSvc = app(IndustrySkillCatalogService::class);
        $payload = [
            'schema_version' => IndustrySkillCatalogSchema::VERSION,
            'nodes' => [
                [
                    'id' => 'node_a',
                    'name' => 'Node A',
                    'topics' => [
                        [
                            'id' => 't1',
                            'name' => 'Topic 1',
                            'ideas' => [
                                ['id' => 'idea_1', 'name' => 'Idea 1'],
                                ['id' => 'idea_2', 'name' => 'Idea 2'],
                            ],
                        ],
                    ],
                ],
                [
                    'id' => 'node_b',
                    'name' => 'Node B',
                    'topics' => [
                        [
                            'id' => 't2',
                            'name' => 'Topic 2',
                            'ideas' => [
                                ['id' => 'idea_3', 'name' => 'Idea 3'],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $payload['synthesis_mode'] = 'semantic';
        $catalogSvc->saveDraft('bags-m', 7, $payload, 1, ['generator' => 'native_semantic', 'synthesis_mode' => 'semantic']);
        $catalogSvc->activate('bags-m', 1, 7, 1);

        DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->insert([
            [
                'site_id' => 4,
                'run_ref' => 'run_1',
                'keyword_id' => 11,
                'batch_no' => 1,
                'state' => 'evaluated',
                'decision' => 'keep',
                'proposal' => json_encode([
                    'skill_mapping' => [
                        'industry_zone' => 'core',
                        'skill_node_id' => 'node_a',
                        'topic_idea_ref' => 'idea_1',
                        'strategy_fit' => 'aligned',
                        'evidence_status' => 'sufficient',
                        'evidence' => ['article_ref' => 'article:100'],
                    ],
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'site_id' => 4,
                'run_ref' => 'run_1',
                'keyword_id' => 12,
                'batch_no' => 1,
                'state' => 'evaluated',
                'decision' => 'keep',
                'proposal' => json_encode([
                    'skill_mapping' => [
                        'industry_zone' => 'breakout',
                        'skill_node_id' => 'node_a',
                        'topic_idea_ref' => 'idea_2',
                        'strategy_fit' => 'partial',
                        'evidence_status' => 'insufficient',
                    ],
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'site_id' => 4,
                'run_ref' => 'run_1',
                'keyword_id' => 13,
                'batch_no' => 1,
                'state' => 'evaluated',
                'decision' => 'keep',
                'proposal' => json_encode([
                    'skill_mapping' => [
                        'industry_zone' => 'discovery',
                        'skill_node_id' => 'node_b',
                        'topic_idea_ref' => 'idea_3',
                        'strategy_fit' => 'aligned',
                        'evidence_status' => 'sufficient',
                    ],
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $metrics = app(IndustryAlignmentMetricsService::class)->forSite(4, 'bags-m', 7, ['node_a', 'node_b']);
        // KF V5.2 (Architect 2026-12-13): topic_idea_ref no longer produces Coverage. Without Canonical Tag relations
        // Skill Coverage is unavailable — never 0% and never an idea-based ratio.
        self::assertFalse($metrics['industry_coverage']['available']);
        self::assertNull($metrics['industry_coverage']['ratio']);
        self::assertFalse($metrics['node_coverage']['available']);
        self::assertSame([null, null], array_column($metrics['node_coverage']['nodes'], 'coverage'));
        self::assertFalse($metrics['skill_coverage']['official']['available']);
        self::assertSame(['complete', 3], [$metrics['survey_coverage']['status'], $metrics['survey_coverage']['inventory_total']]);
        self::assertSame('breakout', $metrics['industry_alignment']['counts']['breakout'] > 0 ? 'breakout' : 'x');
        self::assertGreaterThan(0, $metrics['industry_alignment']['counts']['breakout']);
        self::assertSame(0, $metrics['industry_alignment']['counts']['outside']);

        $band = app(IndustryAlignmentMetricsService::class)->alignmentBand($metrics['industry_alignment']);
        self::assertTrue($band['available']);
        self::assertNotSame('unsurveyed', $band['band']);

        // Focus on node_a only → expansion not auto-fired at low coverage
        $partial = app(IndustryAlignmentMetricsService::class)->forSite(4, 'bags-m', 7, ['node_a']);
        self::assertFalse($partial['expansion']['triggered']);
        self::assertFalse($partial['expansion']['auto_generate']);
        self::assertNull(
            collect($partial['node_coverage']['nodes'])->firstWhere('node_id', 'node_b')['coverage'] ?? null
        );
    }

    public function test_missing_catalog_does_not_report_zero_coverage(): void
    {
        $this->activateRun('run_empty', 10);
        $metrics = app(IndustryAlignmentMetricsService::class)->forSite(4, 'absent', 7);
        self::assertFalse($metrics['industry_coverage']['available']);
        self::assertNull($metrics['industry_coverage']['ratio']);
        self::assertFalse($metrics['expansion']['triggered']);
    }

    public function test_ledger_without_skill_mapping_is_unavailable_not_zero(): void
    {
        $this->activateRun('legacy_rc2', 1);
        $catalogSvc = app(IndustrySkillCatalogService::class);
        $payload = [
            'schema_version' => IndustrySkillCatalogSchema::VERSION,
            'synthesis_mode' => 'semantic',
            'nodes' => [
                [
                    'id' => 'node_a',
                    'name' => 'Node A',
                    'topics' => [[
                        'id' => 't1',
                        'name' => 'Topic 1',
                        'ideas' => [
                            ['id' => 'idea_1', 'name' => 'Idea 1'],
                            ['id' => 'idea_2', 'name' => 'Idea 2'],
                        ],
                    ]],
                ],
                [
                    'id' => 'node_b',
                    'name' => 'Node B',
                    'topics' => [[
                        'id' => 't2',
                        'name' => 'Topic 2',
                        'ideas' => [
                            ['id' => 'idea_3', 'name' => 'Idea 3'],
                        ],
                    ]],
                ],
                [
                    'id' => 'node_c',
                    'name' => 'Node C',
                    'topics' => [[
                        'id' => 't3',
                        'name' => 'Topic 3',
                        'ideas' => [
                            ['id' => 'idea_4', 'name' => 'Idea 4'],
                        ],
                    ]],
                ],
            ],
        ];
        $catalogSvc->saveDraft('bags-unsurveyed', 7, $payload, 1, ['generator' => 'native_semantic', 'synthesis_mode' => 'semantic']);
        $catalogSvc->activate('bags-unsurveyed', 1, 7, 1);

        DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->insert([
            [
                'site_id' => 4,
                'run_ref' => 'legacy_rc2',
                'keyword_id' => 101,
                'batch_no' => 1,
                'state' => 'proposed',
                'decision' => null,
                'proposal' => json_encode(['action' => 'keep', 'note' => 'legacy without skill_mapping'], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $metrics = app(IndustryAlignmentMetricsService::class)->forSite(4, 'bags-unsurveyed', 7);
        self::assertFalse($metrics['node_coverage']['available']);
        self::assertFalse($metrics['industry_coverage']['available']);
        self::assertNull($metrics['industry_coverage']['ratio']);
        foreach ($metrics['node_coverage']['nodes'] as $node) {
            if (($node['applicable'] ?? true) !== true) {
                continue;
            }
            self::assertNull($node['coverage'], 'Unsurveyed node must not coerce to 0%');
            self::assertSame('unavailable', $node['status']);
        }
    }

    public function test_classification_buckets_matched_other_outside_unclassified(): void
    {
        $this->activateRun('run_cls', 4);
        $catalogSvc = app(IndustrySkillCatalogService::class);
        $payload = [
            'schema_version' => IndustrySkillCatalogSchema::VERSION,
            'synthesis_mode' => 'semantic',
            'nodes' => [[
                'id' => 'node_a',
                'name' => 'Node A',
                'topics' => [[
                    'id' => 't1',
                    'name' => 'Topic 1',
                    'ideas' => [
                        ['id' => 'idea_1', 'name' => 'Idea 1'],
                        ['id' => 'idea_2', 'name' => 'Idea 2'],
                        ['id' => 'idea_3', 'name' => 'Idea 3'],
                    ],
                ]],
            ]],
        ];
        $catalogSvc->saveDraft('bags-class', 7, $payload, 1, ['generator' => 'native_semantic', 'synthesis_mode' => 'semantic']);
        $catalogSvc->activate('bags-class', 1, 7, 1);

        DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->insert([
            [
                'site_id' => 4, 'run_ref' => 'run_cls', 'keyword_id' => 201, 'batch_no' => 1, 'state' => 'evaluated', 'decision' => 'keep',
                'proposal' => json_encode(['skill_mapping' => [
                    'industry_zone' => 'core', 'classification' => 'matched', 'skill_node_id' => 'node_a',
                    'topic_idea_ref' => 'idea_1', 'evidence_status' => 'sufficient',
                ]], JSON_UNESCAPED_UNICODE),
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'site_id' => 4, 'run_ref' => 'run_cls', 'keyword_id' => 202, 'batch_no' => 1, 'state' => 'evaluated', 'decision' => 'keep',
                'proposal' => json_encode(['skill_mapping' => [
                    'industry_zone' => 'other', 'classification' => 'other', 'skill_node_id' => null,
                    'expansion_candidate' => true, 'evidence_status' => 'sufficient',
                ]], JSON_UNESCAPED_UNICODE),
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'site_id' => 4, 'run_ref' => 'run_cls', 'keyword_id' => 203, 'batch_no' => 1, 'state' => 'evaluated', 'decision' => 'keep',
                'proposal' => json_encode(['skill_mapping' => [
                    'industry_zone' => 'outside', 'classification' => 'outside', 'skill_node_id' => null,
                    'evidence_status' => 'sufficient',
                ]], JSON_UNESCAPED_UNICODE),
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'site_id' => 4, 'run_ref' => 'run_cls', 'keyword_id' => 204, 'batch_no' => 1, 'state' => 'evaluated', 'decision' => 'keep',
                'proposal' => json_encode(['skill_mapping' => [
                    'industry_zone' => 'unclassified', 'classification' => 'unclassified', 'skill_node_id' => null,
                    'evidence_status' => 'insufficient',
                ]], JSON_UNESCAPED_UNICODE),
                'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        $metrics = app(IndustryAlignmentMetricsService::class)->forSite(4, 'bags-class', 7, ['node_a']);
        self::assertTrue($metrics['classification']['available']);
        self::assertSame(4, $metrics['classification']['denominator']);
        self::assertSame(1, $metrics['classification']['counts']['matched']);
        self::assertSame(1, $metrics['classification']['counts']['other']);
        self::assertSame(1, $metrics['classification']['counts']['outside']);
        self::assertSame(1, $metrics['classification']['counts']['unclassified']);
        self::assertSame(1, $metrics['industry_alignment']['counts']['other']);
        self::assertTrue($metrics['assumptions']['other_is_not_radar_axis']);
    }

    public function test_current_run_isolated_from_historical_assessments_and_resume_keeps_progress(): void
    {
        $catalogSvc = app(IndustrySkillCatalogService::class);
        $payload = [
            'schema_version' => IndustrySkillCatalogSchema::VERSION,
            'synthesis_mode' => 'semantic',
            'nodes' => [[
                'id' => 'node_a', 'name' => 'Node A',
                'topics' => [['id' => 't1', 'name' => 'Topic 1', 'ideas' => [['id' => 'idea_1', 'name' => 'Idea 1']]]],
            ]],
        ];
        $catalogSvc->saveDraft('bags-runs', 7, $payload, 1, ['generator' => 'native_semantic', 'synthesis_mode' => 'semantic']);
        $catalogSvc->activate('bags-runs', 1, 7, 1);

        $now = now();
        $rowsA = [];
        for ($i = 1; $i <= 750; $i++) {
            $rowsA[] = [
                'site_id' => 4, 'run_ref' => 'run_a', 'keyword_id' => $i, 'batch_no' => 1, 'state' => 'evaluated', 'decision' => 'keep',
                'proposal' => json_encode(['skill_mapping' => [
                    'industry_zone' => 'core', 'classification' => 'matched', 'skill_node_id' => 'node_a',
                    'topic_idea_ref' => 'idea_1', 'evidence_status' => 'sufficient', 'evidence' => ['article_ref' => 'article:1'],
                ]], JSON_UNESCAPED_UNICODE),
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rowsA, 200) as $chunk) {
            DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->insert($chunk);
        }

        $this->activateRun('run_b', 1163);
        $emptyB = app(IndustryAlignmentMetricsService::class)->forSite(4, 'bags-runs', 7, ['node_a']);
        self::assertSame('run_b', $emptyB['run_ref']);
        self::assertSame('partial', $emptyB['survey']['status']);
        self::assertSame(0, $emptyB['survey']['evaluated']);
        self::assertFalse($emptyB['classification']['available']);
        self::assertFalse($emptyB['node_coverage']['available']);

        $rowsB = [];
        for ($i = 1; $i <= 100; $i++) {
            $rowsB[] = [
                'site_id' => 4, 'run_ref' => 'run_b', 'keyword_id' => $i, 'batch_no' => 1, 'state' => 'evaluated', 'decision' => 'keep',
                'proposal' => json_encode(['skill_mapping' => [
                    'industry_zone' => 'other', 'classification' => 'other', 'skill_node_id' => null,
                    'evidence_status' => 'sufficient', 'evidence' => ['article_ref' => 'article:2'],
                ]], JSON_UNESCAPED_UNICODE),
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->insert($rowsB);

        $partialB = app(IndustryAlignmentMetricsService::class)->forSite(4, 'bags-runs', 7, ['node_a']);
        self::assertSame(100, $partialB['survey']['evaluated']);
        self::assertSame(1163, $partialB['survey']['inventory_total']);
        self::assertSame(100, $partialB['classification']['denominator']);
        self::assertSame(100, $partialB['classification']['counts']['other']);
        self::assertSame(0, $partialB['classification']['counts']['matched']);

        $resumedB = app(IndustryAlignmentMetricsService::class)->forSite(4, 'bags-runs', 7, ['node_a']);
        self::assertSame($partialB['classification'], $resumedB['classification']);
        self::assertSame(750, DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', 'run_a')->count());
    }

    public function test_current_run_excludes_explicitly_stale_catalog_revision(): void
    {
        $catalogSvc = app(IndustrySkillCatalogService::class);
        $payload = [
            'schema_version' => IndustrySkillCatalogSchema::VERSION, 'synthesis_mode' => 'semantic',
            'nodes' => [['id' => 'node_a', 'name' => 'Node A', 'topics' => [['id' => 't1', 'name' => 'T1', 'ideas' => [['id' => 'idea_1', 'name' => 'I1']]]]]],
        ];
        $catalogSvc->saveDraft('bags-rev', 7, $payload, 1, ['generator' => 'native_semantic', 'synthesis_mode' => 'semantic']);
        $catalogSvc->activate('bags-rev', 1, 7, 1);
        $this->activateRun('run_revision', 2);
        foreach ([1, 2] as $revision) {
            DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->insert([
                'site_id' => 4, 'run_ref' => 'run_revision', 'keyword_id' => 300 + $revision, 'batch_no' => 1,
                'state' => 'evaluated', 'decision' => 'keep',
                'proposal' => json_encode([
                    'catalog_revision' => $revision,
                    'skill_mapping' => ['industry_zone' => 'core', 'classification' => 'matched', 'skill_node_id' => 'node_a', 'evidence_status' => 'sufficient'],
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $metrics = app(IndustryAlignmentMetricsService::class)->forSite(4, 'bags-rev', 7, ['node_a']);
        self::assertSame(2, $metrics['survey']['evaluated'], 'ledger progress counts the full current run');
        self::assertSame(1, $metrics['classification']['denominator'], 'Skill Map excludes the stale catalog revision');
    }

    private function bootSchemas(): void
    {
        $s = Schema::connection('omi_seo_ai');
        $s->dropIfExists('seo_industry_skill_catalogs');
        $s->dropIfExists('seo_foundation_ledger');
        $s->dropIfExists('seo_site_foundations');
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_09_180000_industry_skill_catalog.php')->up();
        $s->create('seo_foundation_ledger', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('run_ref', 64);
            $t->unsignedBigInteger('keyword_id');
            $t->unsignedInteger('batch_no')->default(1);
            $t->string('state', 32);
            $t->string('decision', 32)->nullable();
            $t->json('proposal')->nullable();
            $t->timestamps();
        });
        $s->create('seo_site_foundations', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->unique();
            $t->string('state', 24)->default('surveying');
            $t->string('run_ref', 40)->nullable();
            $t->unsignedInteger('inventory_total')->default(0);
            $t->timestamps();
        });
    }

    private function activateRun(string $runRef, int $inventoryTotal): void
    {
        DB::connection('omi_seo_ai')->table('seo_site_foundations')->updateOrInsert(
            ['site_id' => 4],
            ['state' => 'surveying', 'run_ref' => $runRef, 'inventory_total' => $inventoryTotal, 'created_at' => now(), 'updated_at' => now()]
        );
    }
}
