<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use App\Models\IndustryContextProfile;
use InvalidArgumentException;

/**
 * Shared semantic Skill Catalog prompt for Native + API providers.
 * Does not invent industry axes; Agent synthesizes territories from Industry Context.
 */
final class IndustrySkillCatalogPromptCompiler
{
    /**
     * @param  array<string, mixed>  $payload  industry branches + optional scaffold
     * @return array{prompt: string, schema_version: string, synthesis_mode: string}
     */
    public function compile(array $payload): array
    {
        $key = trim((string) ($payload['industry_context_key'] ?? ''));
        $name = trim((string) ($payload['industry_name'] ?? $key));
        if ($key === '' || $name === '') {
            throw new InvalidArgumentException('SKILL_CATALOG_PROMPT: industry_context_key and industry_name are required.');
        }
        $core = is_array($payload['core'] ?? null) ? $payload['core'] : null;
        $discovery = is_array($payload['discovery'] ?? null) ? $payload['discovery'] : null;
        $breakout = is_array($payload['breakout'] ?? null) ? $payload['breakout'] : null;
        if ($core === null || $discovery === null || $breakout === null) {
            throw new InvalidArgumentException('SKILL_CATALOG_PROMPT: active Core, Discovery and Breakout contexts are required.');
        }
        $match = is_array($payload['match'] ?? null) ? $payload['match'] : null;
        $scaffold = is_array($payload['scaffold'] ?? null) ? $payload['scaffold'] : null;
        $existing = is_array($payload['existing_catalog'] ?? null) ? $payload['existing_catalog'] : null;
        $source = is_array($payload['source_revisions'] ?? null) ? $payload['source_revisions'] : [];
        $notes = trim((string) ($payload['notes'] ?? ''));
        $language = trim((string) ($payload['language'] ?? 'vi')) ?: 'vi';

        $bundle = [
            'industry_context_key' => $key,
            'industry_name' => $name,
            'language' => $language,
            'source_revisions' => $source,
            'core' => $core,
            'discovery' => $discovery,
            'breakout' => $breakout,
            'match' => $match,
            'taxonomy_check' => IndustryTaxonomyRelations::check($match, $discovery, $breakout),
            'deterministic_scaffold' => $scaffold,
            'existing_catalog' => $existing,
            'manager_notes' => $notes !== '' ? $notes : null,
        ];

        // Compact JSON — pretty-print bloated ACP prompts past the ~192KB truncate wall.
        $json = json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new InvalidArgumentException('SKILL_CATALOG_PROMPT: failed to encode industry payload.');
        }

        $rules = [
            'You build an Industry Skill Node Catalog — shared content territories for ALL websites in this industry.',
            'Synthesize meaningful long-term SEO content territories from Core + Discovery + Breakout (Match only for semantic recognition).',
            'Do NOT hardcode a fixed number of radar axes. Do NOT turn every Discovery/Breakout item into its own radar axis.',
            'Top-level nodes must be distinct territories suitable as Radar axes; detailed themes belong under topics/ideas in the Skill Tree.',
            'Preserve provenance: every node/topic/idea must keep knowledge_refs back to source Core groups or Discovery/Breakout item ids when possible.',
            'You may merge many source refs into one node; one source may map to multiple nodes when justified.',
            'Do NOT invent website-specific strategy, selected flags, directions, content_ideas, or coverage percentages.',
            'taxonomy_check.topic_links are Discovery and Breakout topics about the same subject: cover each pair once, in one territory, and keep both source refs in knowledge_refs. A "related" pair is a hint; keep the topics apart when they answer different needs.',
            'taxonomy_check.review lists names that are NOT the same concept although Match lists them together: never merge them.',
            'Territories are SEO opportunities in the industry, not verified business capabilities: never state certificates, capacity, price, MOQ or lead time of the business. Keep every reasonable niche.',
            'Do NOT regenerate Core/Discovery/Breakout/Match. Do NOT create seo_topics or merge Keyword identities.',
            'Use deterministic_scaffold only as a hint for coverage of source material; replace it with semantic territories.',
            'If existing_catalog is present, preserve stable ids for same-named nodes/topics/ideas when meaning is unchanged.',
            'Output ONE JSON object only (optional markdown fence). Schema: skill_catalog.v1',
            'Required top-level: schema_version="skill_catalog.v1", synthesis_mode="semantic", nodes=[...].',
            'Each node: id, name, description, parent_id|null, status, knowledge_refs[], provenance{sources,refs,classification}, topics[{id,name,description,status,knowledge_refs,ideas[{id,name,description,status,knowledge_refs}]}].',
            'classification values: core|discovery|breakout. Write names/descriptions in '.$language.'.',
            'Unknown facts stay empty strings — never invent market volumes, prices, or competitor lists.',
            'Native Desktop may rewrite this prompt to point at a workspace file when the inline payload is too large for ACP.',
        ];

        $prompt = "task: industry.skill_catalog.semantic\n"
            ."industry: {$name} ({$key})\n"
            ."rules:\n- ".implode("\n- ", $rules)."\n\n"
            ."industry_payload_json:\n```json\n{$json}\n```\n\n"
            ."Return JSON now.";

        return [
            'prompt' => $prompt,
            'schema_version' => IndustrySkillCatalogSchema::VERSION,
            'synthesis_mode' => 'semantic',
            'industry_context_key' => $key,
            'industry_name' => $name,
            'source_revisions' => $source,
            'payload_bytes' => strlen($json),
            'prompt_bytes' => strlen($prompt),
        ];
    }

    /**
     * Build compile payload from live Industry revisions.
     *
     * @return array<string, mixed>
     */
    public function payloadFromIndustry(string $industryKey, int $accountOwnerId, ?string $notes = null, ?string $language = 'vi'): array
    {
        $catalogs = app(IndustrySkillCatalogService::class);
        $manager = app(\App\IndustryContext\IndustryContextProfileManager::class);
        $core = $manager->active($industryKey, IndustryContextProfile::TYPE_CORE, $accountOwnerId);
        $discovery = $manager->active($industryKey, IndustryContextProfile::TYPE_DISCOVERY, $accountOwnerId);
        $breakout = $manager->active($industryKey, IndustryContextProfile::TYPE_BREAKOUT, $accountOwnerId);
        $match = $manager->active($industryKey, IndustryContextProfile::TYPE_MATCH, $accountOwnerId);
        if ($core === null || $discovery === null || $breakout === null) {
            throw new InvalidArgumentException('SKILL_CATALOG_BRANCHES_INCOMPLETE: Core, Discovery and Breakout must be active.');
        }
        $scaffold = null;
        try {
            $scaffold = $catalogs->scaffoldFromIndustry($industryKey, $accountOwnerId);
        } catch (\Throwable) {
            $scaffold = null;
        }

        return [
            'industry_context_key' => $industryKey,
            'industry_name' => (string) $core->name,
            'language' => $language ?: 'vi',
            'notes' => $notes,
            'source_revisions' => [
                'core' => (int) $core->getKey(),
                'discovery' => (int) $discovery->getKey(),
                'breakout' => (int) $breakout->getKey(),
                'match' => $match?->getKey(),
            ],
            'core' => $core->context_json,
            'discovery' => $discovery->context_json,
            'breakout' => $breakout->context_json,
            'match' => $match?->context_json,
            'scaffold' => $scaffold,
            'existing_catalog' => $catalogs->active($industryKey, $accountOwnerId),
        ];
    }
}
