<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\AgentRun;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Somebody uses an Idea of the store while somebody else takes it back. Both sides hold the same lock, the store row that
 * keeps the Idea: whoever comes first decides. Used first: the undo sees the use and leaves the Idea. Taken back first:
 * the use is refused, so no plan is built on an Idea that no longer exists.
 */
final class IdeaUseGate
{
    private const STORES = 'seo_content_project_idea_workspaces';

    private const RECEIPTS = 'seo_external_agent_receipts';

    /**
     * @template T
     *
     * @param  list<mixed>  $refs  references of the Ideas being used
     * @param  \Closure(): T  $use  writes the use, in the same transaction as the lock
     * @param  int|null  $alsoSite  a store that $use writes itself: locked together, always in the same order
     * @return T
     */
    public function use(array $refs, \Closure $use, ?int $alsoSite = null): mixed
    {
        $refs = array_values(array_unique(array_filter($refs, static fn ($r): bool => is_string($r) && $r !== '')));
        // Ideas can only be taken back where there are receipts of Agent writes; without them nothing changes here.
        if ($refs === [] || ! Schema::connection('omi_seo_ai')->hasTable(self::RECEIPTS) || ! Schema::connection('omi_seo_ai')->hasTable(self::STORES)) {
            return $use();
        }

        return $this->db()->transaction(function () use ($refs, $use, $alsoSite): mixed {
            $keeps = static fn (object $row): array => array_values(array_intersect($refs, array_column((array) json_decode((string) $row->note_items, true), 'cluster_ref')));
            $ids = $this->db()->table(self::STORES)->get(['id', 'site_id', 'note_items'])->filter(static fn (object $r): bool => $keeps($r) !== [] || (int) $r->site_id === $alsoSite)->pluck('id')->all();
            $there = [];
            // Read again under the lock: an undo that was just finishing has removed its Ideas by now.
            foreach ($this->db()->table(self::STORES)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id', 'note_items']) as $row) {
                $there = [...$there, ...$keeps($row)];
            }
            $gone = array_diff($refs, $there);
            if ($gone !== []) {
                $taken = $this->takenBack($gone);
                if ($taken !== []) {
                    throw new IdeaTakenBack($taken);
                }
            }

            return $use();
        });
    }

    /**
     * References that are in no store are common (an Idea typed in by hand, a topic). Only the history of the undos tells
     * that one was taken back.
     *
     * @param  array<int, string>  $refs
     * @return array<string, string> reference => name
     */
    private function takenBack(array $refs): array
    {
        $out = [];
        foreach ($this->db()->table(self::RECEIPTS)->where('operation', 'planning.ideas-undo')->where('state', RunReceipts::WRITTEN)->whereNotNull('result')->orderBy('id')->lazy(200) as $receipt) {
            foreach ((array) (json_decode((string) $receipt->result, true)['removed'] ?? []) as $item) {
                if (in_array($item['ref'] ?? null, $refs, true)) {
                    $out[$item['ref']] = (string) $item['name'];
                }
            }
        }

        return $out;
    }

    private function db(): Connection
    {
        return DB::connection('omi_seo_ai');
    }
}
