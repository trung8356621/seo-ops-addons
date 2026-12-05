<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Routing;

use InvalidArgumentException;
use Omnichannel\Addons\AgentRuntime\Catalog\Skill\ReadOnlyExecutionBoundary;
use Omnichannel\Addons\AgentRuntime\Catalog\Skill\SkillCatalog;
use Omnichannel\Addons\AgentRuntime\Catalog\Skill\SkillRetrievalCandidates;

/**
 * Builds the runtime Skill Retrieval engine from configuration (SEO-OPS product integration).
 *
 * Profile "v1.4" is the frozen research integration baseline (frozen 2026-12-05T03:31:51Z): variant B input,
 * tool cards rev 5 and the exact policy that ran blind-3. Nothing here is tuned; changing these values is a new
 * research cycle, not a runtime setting. Catalog "real" adds the product Unified Skill Catalog as candidates:
 * active read skills alias their capability, testing skills only when the runtime runs in QA mode, every other
 * skill is recognisable but never executable.
 */
final class SkillRetrievalRuntime
{
    public const ENGINE = 'tool_card_v1';

    public const PROFILES = [
        'v1' => ['tool_cards' => 'tool-cards.json', 'options' => []],
        'v1.4' => [
            'tool_cards' => 'tool-cards-rev5.json',
            'options' => [
                'input' => 'B',
                'languages' => ['vi', 'en'],
                'policy' => [
                    'exec_v13' => true,
                    'mask_titles' => true,
                    'knowledge_guard' => true,
                    'simulated_margin' => 0.06,
                    'rerank_lexical' => 0.16,
                    'lexical_gate' => ['min_overlap' => 0.15, 'bypass_score' => 0.72],
                ],
            ],
        ],
    ];

    private static ?ReadOnlyExecutionBoundary $boundary = null;

    /** The product's structural read-only boundary (fail-closed default when the container has no binding). */
    public static function readOnlyBoundary(): ReadOnlyExecutionBoundary
    {
        return self::$boundary ??= new ReadOnlyExecutionBoundary(SkillCatalog::load(self::resourceRoot().'/catalog'));
    }

    public static function resourceRoot(): string
    {
        return dirname(__DIR__, 2).'/resources/agent/seo-ops';
    }

    /**
     * @param  array<string, mixed>  $config  agent-runtime.skill_retrieval
     */
    public static function build(WeightedRouteEvaluator $evaluator, array $config): ?SkillRetrievalV1
    {
        if (($config['engine'] ?? 'hybrid') !== self::ENGINE) {
            return null;
        }

        return new SkillRetrievalV1($evaluator, self::catalog($config), self::options($config));
    }

    /** @param array<string, mixed> $config */
    public static function catalog(array $config): ToolCardCatalog
    {
        $profile = self::profile($config);
        $cards = ToolCardCatalog::load(self::resourceRoot().'/'.$profile['tool_cards']);
        if (($config['catalog'] ?? 'real') !== 'real') {
            return $cards;
        }
        $skills = SkillCatalog::load((string) ($config['catalog_path'] ?? self::resourceRoot().'/catalog'));

        return $cards->withSimulated((new SkillRetrievalCandidates($skills, (bool) ($config['qa_testing_skills'] ?? false)))->entries());
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function options(array $config): array
    {
        return self::profile($config)['options'];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{tool_cards: string, options: array<string, mixed>}
     */
    private static function profile(array $config): array
    {
        $name = (string) ($config['profile'] ?? 'v1.4');

        return self::PROFILES[$name] ?? throw new InvalidArgumentException("Unknown skill retrieval profile [{$name}].");
    }
}
