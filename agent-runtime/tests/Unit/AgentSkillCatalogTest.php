<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Catalog\Skill\SkillCatalog;
use Omnichannel\Addons\AgentRuntime\Catalog\Skill\SkillCatalogCompiler;
use Omnichannel\Addons\AgentRuntime\Catalog\Skill\SkillCatalogValidator;
use Omnichannel\Addons\AgentRuntime\Catalog\Skill\SkillRetrievalCandidates;
use Omnichannel\Addons\AgentRuntime\Routing\ImplicitSkillMap;
use Omnichannel\Addons\AgentRuntime\Routing\LocalToolRoute;
use Omnichannel\Addons\AgentRuntime\Routing\ToolCardCatalog;
use Omnichannel\Addons\AgentRuntime\Tests\Fixtures\ImplicitSkillMapR1;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/Fixtures/ImplicitSkillMapR1.php';

/** Unified Skill Catalog M0-M3: product registries, reconciliation, generated artefacts, R-1 regression, real catalog. */
final class AgentSkillCatalogTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function catalog(): SkillCatalog
    {
        return SkillCatalog::load(self::root().'/resources/agent/seo-ops/catalog');
    }

    public function test_seo_ops_catalog_is_valid_and_product_scoped(): void
    {
        $catalog = self::catalog();
        $this->assertSame([], (new SkillCatalogValidator())->validate($catalog));
        $this->assertSame('seo-ops', $catalog->productId());
        $this->assertCount(203, $catalog->skills());
        foreach ([$catalog->skills(), $catalog->capabilities(), $catalog->dataTypes(), $catalog->writeOperations()] as $registry) {
            foreach ($registry as $id => $definition) {
                $this->assertSame('seo-ops', $definition['product_id'], (string) $id);
            }
        }
    }

    public function test_master_catalog_codes_are_the_stable_skill_ids(): void
    {
        foreach (array_keys(self::catalog()->skills()) as $id) {
            $this->assertMatchesRegularExpression('/^[A-Z]{2}\d{2}$/', (string) $id);
        }
    }

    public function test_the_nine_conflicting_mappings_are_reconciled(): void
    {
        $catalog = self::catalog();
        $expected = [
            'KW03' => ['biz.keyword.clusters'], 'KW09' => ['biz.keyword.quality'], 'KW11' => ['biz.keyword.vocabulary'],
            'OP05' => ['biz.onpage.high_score'], 'OP07' => ['biz.onpage.metadata'], 'IL03' => ['biz.link.orphans'],
            'IL10' => ['biz.link.broken'], 'OS04' => ['biz.ops.wp_sync'], 'OS08' => ['biz.ops.data_quality'],
        ];
        foreach ($expected as $id => $caps) {
            $skill = $catalog->skill($id);
            $this->assertSame($caps, $skill['capabilities'], $id);
            $this->assertSame('read', $skill['access_mode'], $id);
            $this->assertSame('active', $skill['status'], $id);
            $this->assertNotEmpty($skill['reconciliation'] ?? null, $id);
        }
        $this->assertContains('keywords.inventory', $catalog->skill('KW03')['optional_capabilities']);
    }

    public function test_generic_capability_skills_stay_testing_and_writes_never_dispatch(): void
    {
        $catalog = self::catalog();
        foreach ($catalog->skills() as $id => $skill) {
            if ($skill['status'] === 'active') {
                $this->assertSame('dedicated_capability', $skill['status_basis'], (string) $id);
            }
            if ($skill['status_basis'] === 'generic_capability_only') {
                $this->assertSame('testing', $skill['status'], (string) $id);
            }
            if ($skill['access_mode'] === 'write') {
                $this->assertSame([], $skill['capabilities'], (string) $id);
                $this->assertNotSame('active', $skill['status'], (string) $id);
                $this->assertFalse($catalog->isExecutableRead((string) $id));
            }
        }
        $this->assertSame('testing', $catalog->skill('IL05')['status']); // links.internal is generic for Anchor Text Optimizer
        $this->assertSame('read', $catalog->skill('OS11')['access_mode']); // monitoring item, not a write shortcut
        foreach ($catalog->writeOperations() as $id => $op) {
            $this->assertNull($op['handler'], (string) $id);
            $this->assertSame('plan', $op['approval'], (string) $id);
        }
    }

    public function test_read_skills_declare_semantic_tags_and_output_types(): void
    {
        $catalog = self::catalog();
        foreach ($catalog->skills() as $id => $skill) {
            if ($skill['access_mode'] !== 'read') {
                continue;
            }
            $this->assertIsArray($skill['semantic_tags'], (string) $id);
            foreach (['entity', 'action', 'intent', 'exclude'] as $axis) {
                $this->assertArrayHasKey($axis, $skill['semantic_tags'], (string) $id);
            }
            if ($catalog->isExecutableRead((string) $id)) {
                $this->assertNotEmpty($skill['output_types'], (string) $id);
            }
        }
        $this->assertSame(['orphan_page_finding'], $catalog->skill('IL03')['output_types']);
        $this->assertSame('curated', $catalog->skill('IL03')['semantic_tags']['source']);
    }

    public function test_reused_typed_refs_and_schema_ids(): void
    {
        $catalog = self::catalog();
        $this->assertSame('article:<id>', $catalog->dataType('article')['ref_pattern']);
        $this->assertStringContainsString('seo.access.articles.v2', $catalog->dataType('article')['reuses_schema']);
        $this->assertStringContainsString('seo.access.internal-links.v1', $catalog->dataType('internal_link')['reuses_schema']);
        $this->assertSame('finding', $catalog->dataType('orphan_page_finding')['kind']);
        $this->assertSame([], $catalog->dataType('orphan_page_finding')['write_operations']);
    }

    public function test_generated_tool_cards_and_routing_match_the_runtime_files(): void
    {
        $compiler = new SkillCatalogCompiler(self::catalog());
        $cards = json_decode((string) file_get_contents(self::root().'/resources/agent/seo-ops/tool-cards.json'), true);
        $routing = json_decode((string) file_get_contents(self::root().'/resources/agent/seo-ops/routing.json'), true);
        $this->assertEquals($cards, $compiler->toolCards(), 'tool-cards.json drifted from the catalog: regenerate it');
        $this->assertEquals($routing, $compiler->routing(), 'routing.json drifted from the catalog');
        $this->assertSame('work-history', $cards['tools']['work.stats']['skill']); // reconciled skill id
    }

    public function test_catalog_implicit_skill_matches_implicit_skill_map(): void
    {
        foreach (self::catalog()->capabilities() as $id => $cap) {
            if (! is_array($cap['card']) || ($cap['card']['reject'] ?? false) === true) {
                continue;
            }
            $route = new LocalToolRoute('confident', $cap['card']['capability'] ?? $id, 0.9, true, [], 'test', $cap['family'], $cap['card']['module'] ?? null);
            $this->assertSame($cap['implicit_skill'], ImplicitSkillMap::forRoute($route)['id'] ?? null, (string) $id);
        }
    }

    /** Worktree ImplicitSkillMap is the base; R-1 behaviour is preserved on every real route shape except the documented fixes. */
    public function test_implicit_skill_map_preserves_r1_behaviour(): void
    {
        $fixes = [
            'seo_audit.improve|articles' => 'seo-audit', 'articles.improve|' => 'seo-audit',
            'biz.link.orphans|internal_links' => 'internal-linking', 'biz.link.broken|internal_links' => 'internal-linking', '|internal_links' => 'internal-linking',
            'work.stats|content_projects' => 'work-history', 'work.history|content_projects' => 'work-history',
        ];
        $shapes = [];
        foreach (ToolCardCatalog::load()->tools() as $key => $tool) {
            $shapes[] = [$tool['capability'] ?? $key, $tool['module'] ?? null];
            $shapes[] = [$key, null];
        }
        foreach (['keywords', 'topics', 'articles', 'seo_audit', 'onpage', 'gsc', 'content_projects', 'links', 'internal_links', 'operations', 'work'] as $module) {
            $shapes[] = [null, $module];
        }
        $shapes[] = ['work.stats', 'content_projects'];
        $shapes[] = ['work.history', 'content_projects'];
        $checked = 0;
        foreach ($shapes as [$cap, $module]) {
            $route = new LocalToolRoute('confident', $cap, 0.9, true, [], 'test', 'READ', $module);
            $now = ImplicitSkillMap::forRoute($route)['id'] ?? null;
            $key = ($cap ?? '').'|'.($module ?? '');
            if (array_key_exists($key, $fixes)) {
                $this->assertSame($fixes[$key], $now, $key);
                $this->assertNotSame($fixes[$key], ImplicitSkillMapR1::forRoute($route)['id'] ?? null, "{$key} is no longer a fix");
                continue;
            }
            $this->assertSame(ImplicitSkillMapR1::forRoute($route)['id'] ?? null, $now, $key);
            $checked++;
        }
        $this->assertGreaterThan(60, $checked);
    }

    public function test_real_catalog_replaces_simulated_entries(): void
    {
        $catalog = self::catalog();
        $entries = (new SkillRetrievalCandidates($catalog))->entries();
        $this->assertCount(203, $entries);
        $this->assertSame('biz.link.orphans', $entries['skill.IL03']['alias_of']);
        $this->assertArrayNotHasKey('alias_of', $entries['skill.CW01']); // write skill: recognisable, never executable
        $this->assertArrayNotHasKey('alias_of', $entries['skill.TE12']); // planned
        $cards = ToolCardCatalog::load()->withSimulated($entries);
        $this->assertTrue($cards->tool('skill.TE12')['simulated']);
        $this->assertTrue($cards->tool('skill.CW01')['simulated']);
        $this->assertFalse($cards->tool('skill.IL03')['simulated']);
        $this->assertSame('internal-linking', $cards->tool('skill.IL03')['skill']);
        foreach ($entries as $key => $entry) {
            if (isset($entry['alias_of'])) {
                $this->assertTrue($catalog->isExecutableRead($entry['catalog_skill_id']), (string) $key);
            }
        }
    }

    public function test_core_catalog_code_is_product_independent(): void
    {
        foreach (glob(self::root().'/src/Catalog/Skill/*.php') ?: [] as $file) {
            $this->assertDoesNotMatchRegularExpression('/seo|wordpress|keyword|article/i', (string) file_get_contents($file), basename($file));
        }
    }

    /** B-86: a business capability the router can match must be declared read in the product catalog, or the boundary refuses it. */
    public function test_site_counts_is_a_declared_read_capability(): void
    {
        $boundary = new \Omnichannel\Addons\AgentRuntime\Catalog\Skill\ReadOnlyExecutionBoundary(self::catalog());
        $this->assertSame('allowed', $boundary->decision('biz.site.counts'));
    }
}
