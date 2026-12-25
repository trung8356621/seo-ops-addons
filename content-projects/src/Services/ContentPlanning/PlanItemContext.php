<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentPlanning;

use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectItemOrigin;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SitePlanning\PlanningAttributionWriter;
use Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationSkillMappingService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogService;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicPlanningRef;

/**
 * Where a planned item stands in the Keyword Foundation: its Topic, Tags and Skill. Read once when the item is handed
 * over and kept with the task (planning attribution + origin codes), so the writer and the staff see what was planned.
 */
final class PlanItemContext
{
    private const C = 'omi_seo_ai';

    private const TAG = 'tag:';

    private const SKILL = 'skill:';

    private const MAX_TAGS = 20;

    /** @var array<int, array<string, string>> site id => skill node id => name */
    private array $skillNames = [];

    public function __construct(
        private readonly PlanningAttributionWriter $attribution,
    ) {}

    /** @return array{keyword_id: ?int, topic: array{id: int, name: string}|null, tags: list<string>, skill: array{id: string, name: string}|null} */
    public function forItem(SeoContentPlanItem $item): array
    {
        $siteId = (int) $item->site_id;
        $keywordId = $item->object_type === 'keyword' ? (int) $item->object_id : $this->keywordOfPage($siteId, $item);
        if ($keywordId === null) {
            return ['keyword_id' => null, 'topic' => null, 'tags' => [], 'skill' => null];
        }
        $topic = $this->topic($siteId, $keywordId);

        return ['keyword_id' => $keywordId, 'topic' => $topic, 'tags' => $this->tags($siteId, $keywordId, $topic['id'] ?? null), 'skill' => $this->skill($siteId, $keywordId)];
    }

    /**
     * Origin codes of a context.
     *
     * @param  array{tags: list<string>, skill: array{id: string, name: string}|null}  $context
     * @return list<string>
     */
    public static function codes(array $context): array
    {
        $codes = array_map(static fn (string $t): string => self::TAG.$t, $context['tags']);
        if ($context['skill'] !== null) {
            $codes[] = self::SKILL.$context['skill']['id'].'|'.$context['skill']['name'];
        }

        return $codes;
    }

    /** @param array<string, mixed> $context what forItem() returned */
    public function attribute(SeoProjectTask $task, ?SeoContentProjectItemOrigin $origin, SeoContentPlanItem $item, array $context, string $month, string $source): void
    {
        $this->attribution->writeForTask($task, $origin, [
            'planning_month' => $month,
            'source_type' => $source,
            'source_keyword_id' => $context['keyword_id'],
            'cluster_ref' => $context['topic'] !== null ? TopicPlanningRef::encode($context['topic']['id']) : '',
            'cluster_name_snapshot' => $context['topic']['name'] ?? '',
            'dna_phrases' => array_values((array) (($item->proposal ?? [])['dna'] ?? [])),
        ]);
    }

    /**
     * What was kept with tasks at hand-over.
     *
     * @param  list<int>  $taskIds
     * @return array<int, array{topic: ?string, tags: list<string>, skill: ?string}>
     */
    public function forTasks(array $taskIds): array
    {
        $out = array_fill_keys($taskIds, ['topic' => null, 'tags' => [], 'skill' => null]);
        $schema = Schema::connection(self::C);
        foreach (array_chunk($taskIds, 500) as $ids) {
            if ($schema->hasTable('seo_content_project_task_planning_attributions')) {
                foreach (DB::connection(self::C)->table('seo_content_project_task_planning_attributions')->whereIn('project_task_id', $ids)->pluck('cluster_name_snapshot', 'project_task_id') as $id => $name) {
                    $out[(int) $id]['topic'] = trim((string) $name) ?: null;
                }
            }
            if ($schema->hasTable('seo_content_project_item_origins')) {
                foreach (SeoContentProjectItemOrigin::query()->whereIn('project_task_id', $ids)->get(['project_task_id', 'reason_codes']) as $origin) {
                    foreach ((array) $origin->reason_codes as $code) {
                        $code = (string) $code;
                        if (str_starts_with($code, self::TAG)) {
                            $out[(int) $origin->project_task_id]['tags'][] = substr($code, strlen(self::TAG));
                        } elseif (str_starts_with($code, self::SKILL)) {
                            $out[(int) $origin->project_task_id]['skill'] = explode('|', substr($code, strlen(self::SKILL)), 2)[1] ?? null;
                        }
                    }
                }
            }
        }

        return $out;
    }

    /** The keyword to write for: the Idea's, else the one the item already has (planned phrase, focus keyword of the page). */
    public static function keyword(SeoContentPlanItem $item, string $fallback): string
    {
        $original = $item->original ?? [];
        foreach ([($item->proposal ?? [])['primary_keyword'] ?? '', $original['phrase'] ?? '', $original['focus_keyword'] ?? ''] as $phrase) {
            if (is_string($phrase) && trim($phrase) !== '') {
                return trim($phrase);
            }
        }
        $focus = $item->object_type === 'article'
            ? trim((string) DB::connection(self::C)->table('article_meta')->where('article_id', (int) $item->object_id)->where('meta_key', 'seo_focus_keyword')->value('meta_value'))
            : '';

        return $focus !== '' ? $focus : $fallback;
    }

    /** The keyword a page is written for: its focus keyword, or the keyword that names it as its main page. */
    private function keywordOfPage(int $siteId, SeoContentPlanItem $item): ?int
    {
        $phrases = [(string) (($item->original ?? [])['focus_keyword'] ?? ''), (string) DB::connection(self::C)->table('article_meta')->where('article_id', (int) $item->object_id)->where('meta_key', 'seo_focus_keyword')->value('meta_value'), (string) (($item->proposal ?? [])['primary_keyword'] ?? '')];
        $found = null;
        foreach (array_unique(array_filter(array_map([Keyword::class, 'normalizeFocusPhrase'], $phrases))) as $phrase) {
            $id = (int) Keyword::query()->wherePhraseIdentity($phrase)->value('id');
            if ($id > 0 && $this->known($siteId, $id)) {
                return $id;
            }
            $found ??= $id > 0 ? $id : null;
        }
        foreach (DB::connection(self::C)->table('keyword_meta')->where('meta_key', KeywordMetaKey::siteMainArticleId($siteId))->where('meta_value', (string) (int) $item->object_id)->orderBy('keyword_id')->limit(20)->pluck('keyword_id') as $id) {
            if ($this->known($siteId, (int) $id)) {
                return (int) $id;
            }
            $found ??= (int) $id;
        }

        return $found;
    }

    private function known(int $siteId, int $keywordId): bool
    {
        return $this->topic($siteId, $keywordId) !== null || $this->skill($siteId, $keywordId) !== null;
    }

    /** @return array{id: int, name: string}|null */
    private function topic(int $siteId, int $keywordId): ?array
    {
        if (! Schema::connection(self::C)->hasTable('seo_topic_keywords')) {
            return null;
        }
        $row = DB::connection(self::C)->table('seo_topic_keywords as tk')->join('seo_topics as t', 't.id', '=', 'tk.topic_id')
            ->where('tk.site_id', $siteId)->where('t.site_id', $siteId)->where('tk.keyword_id', $keywordId)->first(['t.id', 't.name']);

        return $row !== null ? ['id' => (int) $row->id, 'name' => trim((string) $row->name)] : null;
    }

    /**
     * Tags of the keyword (canonical), then the Owner's own tags of its Topic.
     *
     * @return list<string>
     */
    private function tags(int $siteId, int $keywordId, ?int $topicId): array
    {
        $schema = Schema::connection(self::C);
        $db = DB::connection(self::C);
        $tags = $schema->hasTable('seo_keyword_range_tags')
            ? $db->table('seo_keyword_range_tags as kt')->join('seo_range_tags as t', 't.id', '=', 'kt.tag_id')->where('kt.site_id', $siteId)->where('kt.keyword_id', $keywordId)->orderBy('kt.id')->pluck('t.label')->all()
            : [];
        if ($topicId !== null && $schema->hasTable('seo_topic_tag_assignments')) {
            $tags = array_merge($tags, $db->table('seo_topic_tag_assignments as x')->join('seo_topic_tags as t', 't.id', '=', 'x.tag_id')->where('t.site_id', $siteId)->where('x.topic_id', $topicId)->orderBy('t.name')->pluck('t.name')->all());
        }

        return array_slice(array_values(array_unique(array_filter(array_map(static fn ($t): string => trim((string) $t), $tags)))), 0, self::MAX_TAGS);
    }

    /** @return array{id: string, name: string}|null */
    private function skill(int $siteId, int $keywordId): ?array
    {
        if (! Schema::connection(self::C)->hasTable('seo_object_assessments')) {
            return null;
        }
        $value = json_decode((string) DB::connection(self::C)->table('seo_object_assessments')->where('site_id', $siteId)->where('object_type', 'keyword')->where('object_id', $keywordId)
            ->where('field', FoundationSkillMappingService::FIELD)->whereNull('superseded_at')->orderByDesc('id')->value('value'), true);
        $id = is_array($value) ? trim((string) ($value['skill_node_id'] ?? '')) : '';

        return $id !== '' ? ['id' => $id, 'name' => $this->skillNames($siteId)[$id] ?? $id] : null;
    }

    /** @return array<string, string> */
    private function skillNames(int $siteId): array
    {
        if (! isset($this->skillNames[$siteId])) {
            $site = Site::query()->find($siteId);
            $catalog = $site instanceof Site ? app(IndustrySkillCatalogService::class)->active(trim((string) $site->getMeta('seo_industry_context_key')), (int) $site->user_id) : null;
            $this->skillNames[$siteId] = [];
            foreach ((array) ($catalog['nodes'] ?? []) as $node) {
                $this->skillNames[$siteId][(string) ($node['id'] ?? '')] = trim((string) ($node['name'] ?? $node['label'] ?? '')) ?: (string) ($node['id'] ?? '');
            }
        }

        return $this->skillNames[$siteId];
    }
}
