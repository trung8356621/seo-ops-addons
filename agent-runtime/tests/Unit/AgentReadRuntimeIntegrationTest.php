<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Catalog\Skill\SkillCatalog;
use Omnichannel\Addons\AgentRuntime\Catalog\Skill\SkillRetrievalCandidates;
use Omnichannel\Addons\AgentRuntime\Routing\SkillRetrievalRuntime;
use Omnichannel\Addons\AgentRuntime\Routing\SkillRetrievalV1;
use Omnichannel\Addons\AgentRuntime\Routing\WeightedEvaluation;
use Omnichannel\Addons\AgentRuntime\Routing\WeightedRouteEvaluator;
use PHPUnit\Framework\TestCase;

/**
 * Native Agent Read Runtime Integration: the runtime builds frozen V1.4 over the real Unified Skill Catalog,
 * and skill status decides what may execute (active: yes; testing: QA runtime only; planned/disabled: never).
 */
final class AgentReadRuntimeIntegrationTest extends TestCase
{
    /** Exact policy recorded in V14_FREEZE.txt (frozen 2026-12-05T03:31:51Z, before blind-3). */
    private const V14_FREEZE_POLICY = '{"exec_v13":true,"mask_titles":true,"knowledge_guard":true,"simulated_margin":0.06,"rerank_lexical":0.16,"lexical_gate":{"min_overlap":0.15,"bypass_score":0.72}}';

    private static function evaluator(): WeightedRouteEvaluator
    {
        return new class implements WeightedRouteEvaluator
        {
            public function evaluate(string $query, array $groups): WeightedEvaluation
            {
                return new WeightedEvaluation('none', null, []);
            }
        };
    }

    private static function catalogDir(): string
    {
        return SkillRetrievalRuntime::resourceRoot().'/catalog';
    }

    public function test_default_engine_keeps_the_existing_router(): void
    {
        $this->assertNull(SkillRetrievalRuntime::build(self::evaluator(), []));
        $this->assertNull(SkillRetrievalRuntime::build(self::evaluator(), ['engine' => 'hybrid']));
    }

    public function test_profile_v14_is_the_frozen_baseline(): void
    {
        $options = SkillRetrievalRuntime::options(['engine' => 'tool_card_v1']);
        $this->assertSame(self::V14_FREEZE_POLICY, json_encode($options['policy'], JSON_PRESERVE_ZERO_FRACTION));
        $this->assertSame('B', $options['input']);
        $this->assertSame('tool-cards-rev5.json', SkillRetrievalRuntime::PROFILES['v1.4']['tool_cards']);
        $engine = SkillRetrievalRuntime::build(self::evaluator(), ['engine' => 'tool_card_v1']);
        $this->assertInstanceOf(SkillRetrievalV1::class, $engine);
        $this->assertSame(30 + 203, count($engine->catalog()->tools()));
    }

    public function test_status_boundary_active_executes_testing_is_qa_only_planned_never(): void
    {
        $runtime = SkillRetrievalRuntime::catalog(['engine' => 'tool_card_v1']);
        $qa = SkillRetrievalRuntime::catalog(['engine' => 'tool_card_v1', 'qa_testing_skills' => true]);
        $catalog = SkillCatalog::load(self::catalogDir());
        $counts = ['runtime' => 0, 'qa' => 0];
        foreach ($catalog->skills() as $id => $skill) {
            $key = SkillRetrievalCandidates::KEY_PREFIX.$id;
            $inRuntime = ($runtime->tool($key)['simulated'] ?? true) === false;
            $inQa = ($qa->tool($key)['simulated'] ?? true) === false;
            $counts['runtime'] += (int) $inRuntime;
            $counts['qa'] += (int) $inQa;
            if ($skill['status'] === 'active') {
                $this->assertSame($catalog->isExecutableRead($id), $inRuntime, $id);
                $this->assertSame($inRuntime, $inQa, $id);
            } elseif ($skill['status'] === 'testing') {
                $this->assertFalse($inRuntime, "{$id}: testing skill must not execute outside QA");
                $this->assertSame($catalog->isExecutableRead($id), $inQa, $id);
            } else {
                $this->assertFalse($inRuntime || $inQa, "{$id}: {$skill['status']} skill must never execute");
            }
        }
        $this->assertSame(13, $counts['runtime']);
        $this->assertSame(32, $counts['qa']);
        $this->assertTrue($runtime->tool('skill.IL05')['simulated']); // testing, generic links.internal only
        $this->assertFalse($qa->tool('skill.IL05')['simulated']);
        $this->assertFalse($runtime->tool('skill.IL03')['simulated']); // active, biz.link.orphans
    }

    public function test_disabled_skills_never_execute_even_in_qa(): void
    {
        $dir = sys_get_temp_dir().'/agent-catalog-disabled-'.bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            foreach (glob(self::catalogDir().'/*.json') ?: [] as $file) {
                copy($file, $dir.'/'.basename($file));
            }
            $skills = json_decode((string) file_get_contents($dir.'/skills.json'), true);
            foreach ($skills['skills'] as &$skill) {
                if (in_array($skill['id'], ['IL03', 'IL05'], true)) {
                    $skill['status'] = 'disabled';
                }
            }
            unset($skill);
            file_put_contents($dir.'/skills.json', json_encode($skills, JSON_UNESCAPED_UNICODE));
            $catalog = SkillCatalog::load($dir);
            foreach ([false, true] as $qa) {
                $this->assertFalse($catalog->isRuntimeExecutable('IL03', $qa));
                $entries = (new SkillRetrievalCandidates($catalog, $qa))->entries();
                $this->assertArrayNotHasKey('alias_of', $entries['skill.IL03']);
                $this->assertArrayNotHasKey('alias_of', $entries['skill.IL05']);
            }
            $cards = SkillRetrievalRuntime::catalog(['engine' => 'tool_card_v1', 'catalog_path' => $dir, 'qa_testing_skills' => true]);
            $this->assertTrue($cards->tool('skill.IL03')['simulated']);
        } finally {
            array_map('unlink', glob($dir.'/*') ?: []);
            rmdir($dir); // only the temp copy created above
        }
    }

    public function test_catalog_none_keeps_tool_cards_only(): void
    {
        $cards = SkillRetrievalRuntime::catalog(['engine' => 'tool_card_v1', 'catalog' => 'none']);
        $this->assertNull($cards->tool('skill.IL03'));
        $this->assertNotNull($cards->tool('biz.link.orphans'));
    }
}
