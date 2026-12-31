<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Keywords;

use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Services\Foundation\MasterStrategyService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService;

/**
 * What the Keyword Foundation already knows about a keyword, read against the strategy in effect. The keyword store and
 * Planning both read it here, so they cannot tell two stories. Read only: nothing is stored, no AI is asked.
 *
 * The survey answered every keyword, also those it left as they were ("keep"): that answer stands on the ledger row and
 * counts like one that changed something.
 */
final class KeywordStrategyReader
{
    /** The Agent has not looked at it. */
    public const NOT_SURVEYED = 'not_surveyed';

    /** Surveyed, of use to the industry, and something ties it to the strategy in effect. */
    public const FIT = 'fit';

    /** The Agent said junk or outside the strategy, and nothing about that changed since. */
    public const OFF = 'off_strategy';

    /** Surveyed against topics that changed since, and nothing else ties it to the topics of now. */
    public const RECHECK = 'recheck';

    /** Surveyed, but nothing says which topic it would serve. Never taken for a fit. */
    public const UNKNOWN = 'unknown';

    public const STATES = [self::NOT_SURVEYED, self::FIT, self::OFF, self::RECHECK, self::UNKNOWN];

    private const C = 'omi_seo_ai';

    private const USEFUL = ['core', 'support', 'support_expertise', 'support_traffic'];

    private const NEGATIVE = ['junk', 'off_strategy'];

    /** Ledger rows that carry an answer of the Agent; queued, retrieved and failed ones do not. */
    private const ANSWERED = ['evaluated', 'proposed', 'approved', 'rejected', 'applied'];

    public function __construct(private readonly MasterStrategyService $strategies) {}

    /**
     * @param  array<int, string>  $phrases  keyword id => phrase
     * @return array<int, array<string, mixed>> keyword id => {state, relevance, relevance_from, surveyed_version, group, topic_id, topic_name, basis, match, candidates}
     */
    public function read(int $siteId, array $phrases): array
    {
        $active = $this->strategies->active($siteId);
        $body = $active['body'] ?? [];
        $linker = new KeywordTopicLinker((array) ($body['directions'] ?? []), (array) ($body['core_topics'] ?? []), $this->topicsElsewhere($siteId));
        $answers = $this->answers($siteId, $phrases);
        $stored = $this->stored($siteId, array_keys($phrases));
        $tags = $this->tags($siteId, array_keys($phrases));
        $versions = $this->versions($siteId);
        $differences = [];
        $out = [];
        foreach ($phrases as $id => $phrase) {
            $fact = $this->fact($answers[$id] ?? null, $stored[$id] ?? [], $versions) + ['phrase' => (string) $phrase, 'tags' => $tags[$id] ?? []];
            $v = $fact['version'];
            if ($active !== null && $v !== null && $v !== $active['version']) {
                $differences[$v] ??= $this->difference($siteId, $v, $body['directions']);
            }
            $out[$id] = self::evaluate($fact, $linker, $active === null, $v === null ? null : ($differences[$v] ?? null));
        }

        return $out;
    }

    /**
     * One keyword, from facts already read (no database).
     *
     * @param  array{phrase: string, tags?: list<string>, surveyed?: bool, relevance?: ?string, relevance_from?: ?string, group?: ?string, version?: ?int, stored?: list<string>}  $fact
     * @param  ?StrategyDifference  $since  what changed since the survey; null when nothing did
     * @return array<string, mixed>
     */
    public static function evaluate(array $fact, KeywordTopicLinker $linker, bool $noStrategy = false, ?StrategyDifference $since = null): array
    {
        $group = $fact['group'] ?? null;
        $relevance = $fact['relevance'] ?? null;
        $link = $linker->link(['phrase' => $fact['phrase'], 'node' => $group, 'tags' => $fact['tags'] ?? [], 'stored' => $fact['stored'] ?? []]);
        $tied = $link['basis'] !== null && $link['basis'] !== 'group';
        $touched = $since !== null && $since->touches($group);
        $state = match (true) {
            ! ($fact['surveyed'] ?? false) => self::NOT_SURVEYED,
            $relevance === 'junk' => self::OFF,
            // Judged against other topics: a topic of now that names it, or a changed topic of its group, reopens it.
            $relevance === 'off_strategy' => $touched || ($since !== null && $tied) ? self::RECHECK : self::OFF,
            $tied && in_array($relevance, [...self::USEFUL, 'peripheral_valuable'], true) => self::FIT,
            $touched && in_array($relevance, self::USEFUL, true) => self::RECHECK,
            default => self::UNKNOWN,
        };

        return ['state' => $state, 'relevance' => $relevance, 'relevance_from' => $relevance === null ? null : ($fact['relevance_from'] ?? null), 'surveyed_version' => $fact['version'] ?? null, 'group' => $group,
            // Tied to the strategy in effect. Without any strategy there is nothing to be outside of.
            'in_strategy' => $noStrategy || ($tied && $state !== self::OFF && $state !== self::RECHECK)] + $link;
    }

    /**
     * The last answer of the Agent per keyword, over all survey runs with the present way of classifying: a later run may
     * hold a part of the inventory only. An answer about another wording of the keyword does not count.
     *
     * @param  array<int, string>  $phrases
     * @return array<int, array<string, mixed>>
     */
    private function answers(int $siteId, array $phrases): array
    {
        if ($phrases === [] || ! Schema::connection(self::C)->hasTable('seo_foundation_ledger')) {
            return [];
        }
        $run = DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->first(['run_ref', 'audit_strategy_version']);
        $out = [];
        foreach (array_chunk(array_keys($phrases), 1000) as $chunk) {
            foreach (DB::connection(self::C)->table('seo_foundation_ledger')->where('site_id', $siteId)->whereIn('keyword_id', $chunk)->whereIn('state', self::ANSWERED)
                ->whereNotNull('proposal')->orderBy('id')->get(['keyword_id', 'run_ref', 'phrase_hash', 'state', 'decision', 'proposal', 'evaluated_at']) as $row) {
                $id = (int) $row->keyword_id;
                $p = json_decode((string) $row->proposal, true);
                if (! is_array($p) || ($p['classification_policy'] ?? null) !== SiteFoundationService::CLASSIFICATION_POLICY
                    || (string) $row->phrase_hash !== SiteFoundationService::phraseHash((string) $phrases[$id]) || (string) $row->evaluated_at < (string) ($out[$id]['at'] ?? '')) {
                    continue;
                }
                if ($row->state === 'rejected' && in_array($p['relevance'] ?? null, self::NEGATIVE, true)) {
                    $p['relevance'] = null; // a person said no to it
                }
                $version = $p['strategy_version'] ?? ($run !== null && $run->run_ref === $row->run_ref ? $run->audit_strategy_version : null);
                $out[$id] = ['at' => (string) $row->evaluated_at, 'relevance' => is_string($p['relevance'] ?? null) ? $p['relevance'] : null, 'version' => is_numeric($version) ? (int) $version : null,
                    'group' => is_string($p['skill_mapping']['skill_node_id'] ?? null) ? $p['skill_mapping']['skill_node_id'] : null, 'topics' => array_values(array_filter((array) ($p['directions'] ?? []), 'is_string'))];
            }
        }

        return $out;
    }

    /**
     * Approved values. A value a person set always wins; an Agent value loses to a later answer on the ledger.
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, array{value: mixed, manual: bool, at: string}>>
     */
    private function stored(int $siteId, array $ids): array
    {
        if ($ids === [] || ! Schema::connection(self::C)->hasTable('seo_object_assessments')) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::connection(self::C)->table('seo_object_assessments')->where('site_id', $siteId)->where('object_type', 'keyword')->whereIn('object_id', $chunk)
                ->whereNull('superseded_at')->whereIn('field', ['relevance', 'strategy_directions', 'skill_mapping'])->orderBy('id')->get(['object_id', 'field', 'value', 'source', 'created_at']) as $row) {
                $out[(int) $row->object_id][(string) $row->field] = ['value' => json_decode((string) $row->value, true), 'manual' => $row->source === 'manual', 'at' => (string) $row->created_at];
            }
        }

        return $out;
    }

    /**
     * @param  ?array<string, mixed>  $answer
     * @param  array<string, array{value: mixed, manual: bool, at: string}>  $stored
     * @param  array<int, string>  $versions  version => when it came into effect, oldest first
     * @return array<string, mixed>
     */
    private function fact(?array $answer, array $stored, array $versions): array
    {
        $newer = static fn (string $field): bool => isset($stored[$field]) && ($answer === null || $stored[$field]['manual'] || $stored[$field]['at'] >= $answer['at']);
        $relevance = $newer('relevance') && is_string($stored['relevance']['value']) ? $stored['relevance']['value'] : null;
        $from = $relevance === null ? 'survey' : ($stored['relevance']['manual'] ? 'manager' : 'approved');
        $group = $newer('skill_mapping') ? ($stored['skill_mapping']['value']['skill_node_id'] ?? null) : null;
        $topics = $newer('strategy_directions') ? array_values(array_filter((array) $stored['strategy_directions']['value'], 'is_string')) : [];
        $at = $answer['at'] ?? ($stored['relevance']['at'] ?? null);
        $version = $answer['version'] ?? null;
        if ($version === null && $at !== null) {
            foreach ($versions as $v => $since) {
                $version = $since <= $at ? $v : $version; // the version in effect at that moment
            }
        }

        return ['surveyed' => $answer !== null || $relevance !== null, 'relevance' => $relevance ?? ($answer['relevance'] ?? null), 'relevance_from' => $from,
            'group' => is_string($group) ? $group : ($answer['group'] ?? null), 'version' => $version, 'stored' => $topics !== [] ? $topics : ($answer['topics'] ?? [])];
    }

    /** @param list<int> $ids @return array<int, list<string>> Canonical Tags in use */
    private function tags(int $siteId, array $ids): array
    {
        $schema = Schema::connection(self::C);
        if ($ids === [] || ! $schema->hasTable('seo_keyword_range_tags') || ! $schema->hasTable('seo_range_tags')) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::connection(self::C)->table('seo_keyword_range_tags as k')->join('seo_range_tags as t', 't.id', '=', 'k.tag_id')->where('k.site_id', $siteId)
                ->where('t.state', 'active')->whereIn('k.keyword_id', $chunk)->orderBy('k.id')->get(['k.keyword_id', 't.label']) as $row) {
                $out[(int) $row->keyword_id][] = (string) $row->label;
            }
        }

        return $out;
    }

    /** @return array<int, string> version => when it came into effect, oldest first */
    private function versions(int $siteId): array
    {
        return DB::connection(self::C)->table('seo_master_strategies')->where('site_id', $siteId)->whereNotNull('approved_at')->orderBy('version')
            ->pluck('approved_at', 'version')->map(static fn ($at): string => (string) $at)->all();
    }

    /** @return list<string> names of the topics in use on the other websites of the same owner */
    private function topicsElsewhere(int $siteId): array
    {
        $owner = Site::query()->whereKey($siteId)->value('user_id');
        $names = [];
        foreach ($owner === null ? [] : Site::query()->where('user_id', $owner)->where('id', '!=', $siteId)->orderBy('id')->pluck('id') as $id) {
            foreach ((array) ($this->strategies->active((int) $id)['body']['directions'] ?? []) as $d) {
                if (($d['status'] ?? 'active') === 'active') {
                    $names[] = (string) ($d['name'] ?? '');
                }
            }
        }

        return $names;
    }

    /** @param list<array<string, mixed>> $now topics of the strategy in effect */
    public function difference(int $siteId, int $version, array $now): ?StrategyDifference
    {
        $then = $this->strategies->version($siteId, $version);

        return $then === null ? null : new StrategyDifference($then['body']['directions'], $now);
    }
}
