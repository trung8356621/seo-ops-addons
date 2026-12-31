<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Which candidates a month plan takes for a website, and in what order. The real plan (PlanningAutomationService) and
 * the trial plan (PlanningSimulationService) ask here, so both pick the same articles. Read only.
 *
 * Pools are kept for the life of the object (one request): several child plans read the same pool.
 */
final class PlanningCandidateSelection
{
    /** @var (callable(int, string, ?string, int): list<array<string, mixed>>)|null */
    private $provider = null;

    /** @var array<string, list<array<string, mixed>>> */
    private array $pools = [];

    /** @var array<string, array<string, mixed>> */
    private array $summaries = [];

    /** @var array<string, int>|null intent key => website that writes it */
    private ?array $intentOwners = null;

    /** Tests replace the candidate source (keywords for NEW, articles for REWRITE). */
    public function setProvider(?callable $provider): void
    {
        $this->provider = $provider;
    }

    /**
     * The ranked, filtered candidate pool of one website (full range, see PlanningCandidatePoolService). Reservations
     * are skipped later by whoever writes the plan.
     *
     * @return list<array<string, mixed>>
     *
     * @throws PlanningCandidatesUnreadableException when it could not be read, or only in part. Nothing is kept then: the next call reads again.
     */
    public function rows(int $siteId, string $kind, int $limit): array
    {
        if ($this->provider !== null) {
            return array_values(($this->provider)($siteId, $kind, null, $limit));
        }
        $key = $siteId.':'.$kind;
        if (! isset($this->pools[$key])) {
            $domain = $this->domains([$siteId])[$siteId] ?? null;
            $error = null;
            try {
                $pool = app(PlanningCandidatePoolService::class)->pool($siteId, $kind, $domain);
            } catch (\Throwable $e) {
                $error = $e;
            }
            if ($error !== null || ($pool['read_failed'] ?? false) === true) {
                Log::warning('planning.automation.candidates_failed', ['site_id' => $siteId, 'kind' => $kind, 'error' => $error?->getMessage() ?? 'read_failed']);
                throw new PlanningCandidatesUnreadableException($siteId, $kind, $domain ?? '#'.$siteId, $error);
            }
            $this->pools[$key] = $pool['items'];
            unset($pool['items'], $pool['excluded_samples']);
            $this->summaries[$key] = $pool;
        }

        return $this->pools[$key];
    }

    /**
     * Websites whose candidates cannot be read now. What is read here is kept for the plan.
     *
     * @param  list<int>  $siteIds
     * @return array<int, PlanningCandidatesUnreadableException> site => error
     */
    public function unreadable(array $siteIds, string $kind): array
    {
        $out = [];
        foreach ($siteIds as $siteId) {
            try {
                $this->rows((int) $siteId, $kind, 1000);
            } catch (PlanningCandidatesUnreadableException $e) {
                $out[(int) $siteId] = $e;
            }
        }

        return $out;
    }

    /** What was read so far no longer holds: plans that kept keywords are about to change. */
    public function forget(): void
    {
        $this->pools = [];
        $this->summaries = [];
        $this->intentOwners = null;
    }

    /** Numbers of a pool already read (scanned, eligible, excluded with reason); null when it was not. @return array<string, mixed>|null */
    public function summary(int $siteId, string $kind): ?array
    {
        return $this->summaries[$siteId.':'.$kind] ?? null;
    }

    /**
     * The candidates of one website in the order the plan takes them.
     *
     * @param  list<int>  $siteIds  every website of the plan: a search belongs to one of them
     * @param  list<string>  $topics
     * @return list<array<string, mixed>>
     */
    public function ordered(int $ownerId, int $siteId, string $kind, int $limit, array $siteIds, array $topics = []): array
    {
        $rows = $this->rows($siteId, $kind, $limit);
        if ($kind === 'new') {
            // A search a single plan (Kế hoạch lẻ) already holds is not planned a second time.
            $held = app(PlanningStandaloneService::class)->heldIntents($ownerId, $siteId);
            $rows = $held === [] ? $rows : array_values(array_filter($rows, static fn (array $r): bool => ! isset($held[PlanningCandidatePoolService::intentKey((string) ($r['phrase'] ?? ''))])));
            $rows = $this->ownedFirst($siteId, $rows, $siteIds);
        }

        return $this->topicFirst($rows, $topics);
    }

    /**
     * Candidates whose phrase / title carries one of the Agent's topics for this child plan come first; rank kept.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $topics
     * @return list<array<string, mixed>>
     */
    private function topicFirst(array $rows, array $topics): array
    {
        $folded = array_values(array_filter(array_map(static fn ($t): string => PlanningCandidatePoolService::fold((string) $t), $topics), static fn (string $t): bool => count(explode(' ', $t)) >= 2));
        if ($folded === [] || $rows === []) {
            return $rows;
        }
        $hit = [];
        $rest = [];
        $last = [];
        foreach ($rows as $row) {
            if (($row['last'] ?? false) === true) {
                $last[] = $row; // a repeat or a phrase without a topic of its own: the Agent's topics do not lift it

                continue;
            }
            $text = ' '.PlanningCandidatePoolService::fold((string) ($row['phrase'] ?? '').' '.(string) ($row['title'] ?? '').' '.(string) ($row['topic'] ?? '')).' ';
            $match = false;
            foreach ($folded as $t) {
                if (str_contains($text, ' '.$t.' ')) {
                    $match = true;
                    break;
                }
            }
            if ($match) {
                $hit[] = $row;
            } else {
                $rest[] = $row;
            }
        }

        return array_merge($hit, $rest, $last);
    }

    /**
     * One search, one website: a phrase another website of the session has a better claim to (its approved Master
     * Strategy covers it, then the higher score) goes last here. An equal claim decides nothing: both websites keep the
     * phrase and the work plan reports the duplicate for the Agent or the Owner.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<int>  $siteIds
     * @return list<array<string, mixed>>
     */
    private function ownedFirst(int $siteId, array $rows, array $siteIds): array
    {
        if ($this->intentOwners === null) {
            $best = [];
            foreach (array_values(array_unique(array_map('intval', $siteIds))) as $id) {
                foreach ($this->rows($id, 'new', 1000) as $row) {
                    if (($row['last'] ?? false) === true || ! isset($row['phrase'], $row['signals'])) {
                        continue;
                    }
                    $claim = [($row['signals']['in_strategy'] ?? false) ? 1 : 0, (float) ($row['score'] ?? 0)];
                    $key = PlanningCandidatePoolService::intentKey((string) $row['phrase']);
                    if (! isset($best[$key]) || $claim > $best[$key][1]) {
                        $best[$key] = [$id, $claim];
                    } elseif ($claim == $best[$key][1] && $best[$key][0] !== $id) {
                        $best[$key][0] = null;
                    }
                }
            }
            $this->intentOwners = array_filter(array_map(static fn (array $b): ?int => $b[0], $best));
        }
        $own = [];
        $other = [];
        foreach ($rows as $row) {
            $key = isset($row['phrase']) ? PlanningCandidatePoolService::intentKey((string) $row['phrase']) : '';
            if (($this->intentOwners[$key] ?? $siteId) === $siteId) {
                $own[] = $row;
            } else {
                $other[] = $row + ['last' => true];
            }
        }

        return array_merge($own, $other);
    }

    /**
     * Websites of this Owner that already have the focus article of a keyword (site-scoped main article meta).
     * Evidence for the responsible website of a duplicated topic.
     *
     * @param  list<int>  $siteIds
     * @param  list<int>  $keywordIds
     * @return array<int, list<int>>
     */
    public function existingContentSites(array $siteIds, array $keywordIds): array
    {
        $keywordIds = array_values(array_unique(array_filter(array_map('intval', $keywordIds))));
        if ($keywordIds === [] || $siteIds === []) {
            return [];
        }
        $keys = [];
        foreach ($siteIds as $siteId) {
            $keys[\Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey::siteMainArticleId((int) $siteId)] = (int) $siteId;
        }
        $out = [];
        try {
            foreach (array_chunk($keywordIds, 1000) as $chunk) {
                foreach (DB::connection('omi_seo_ai')->table('keyword_meta')->whereIn('keyword_id', $chunk)->whereIn('meta_key', array_keys($keys))
                    ->whereNotNull('meta_value')->where('meta_value', '!=', '')->where('meta_value', '!=', '0')
                    ->get(['keyword_id', 'meta_key']) as $row) {
                    $out[(int) $row->keyword_id][] = $keys[(string) $row->meta_key];
                }
            }
        } catch (\Throwable $e) {
            Log::warning('planning.work_plan.existing_content_failed', ['error' => $e->getMessage()]);
        }

        return $out;
    }

    /**
     * @param  list<int>  $siteIds
     * @return array<int, string>
     */
    public function domains(array $siteIds): array
    {
        try {
            return \App\Models\Site::query()->whereIn('id', $siteIds)->pluck('domain', 'id')->map(static fn ($d): string => (string) $d)->all();
        } catch (\Throwable $e) {
            Log::warning('planning.work_breakdown.domains_failed', ['error' => $e->getMessage()]);

            return [];
        }
    }
}
