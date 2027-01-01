<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\AgentRun;

use App\Api\ExternalAgent\AgentRunRefusal;
use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor;
use App\Api\ExternalAgent\Contracts\ExternalAgentRunOperations;
use App\Models\Site;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\AuditNotes\AuditNoteDnaNormalizer as Note;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\IdeaManager\IdeaWorkspacePersistenceService as Store;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectKeywordGuard;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCandidatePoolService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PrepareIdeaContextService;

/**
 * The first write an Agent run may propose (AG-02 P11): new Ideas for the store of one website, and taking them back.
 *
 * Every proposed Idea gets its reference from the server when it is proposed. That reference goes into the store, into the
 * receipt and into the history, so the link proposal ↔ record never depends on a name. The undo removes only references
 * its own action wrote, and only while the Idea is unchanged and unused.
 */
final class IdeaRunOperations implements ExternalAgentRunOperations
{
    public const MAX_IDEAS = 30;

    private const C = 'omi_seo_ai';

    private const TABLE = 'seo_content_project_idea_workspaces';

    private const OPERATIONS = [
        'planning.ideas-add' => ['level' => 1, 'effects' => ['creates_draft'], 'proposable' => true, 'undo' => 'ideas-undo'],
        // Only built by undoInput() from a receipt: no run can ask for it, and there is no HTTP action of this name.
        'planning.ideas-undo' => ['level' => 1, 'effects' => ['deletes'], 'proposable' => false, 'undo' => null],
    ];

    public function __construct(
        private readonly RunReceipts $receipts,
        private readonly IdeaUsage $usage,
        private readonly ContentProjectKeywordGuard $guard,
        private readonly PrepareIdeaContextService $prepare,
    ) {}

    public function describe(string $workflow, string $action): ?array
    {
        return self::OPERATIONS[$workflow.'.'.$action] ?? null;
    }

    public function normalize(string $workflow, string $action, array $input, ExternalAgentManagerActor $actor): array
    {
        $siteId = is_int($input['site_id'] ?? null) ? $input['site_id'] : 0;
        $ideas = $input['ideas'] ?? null;
        if ($siteId < 1) {
            throw new AgentRunRefusal('action_invalid', 'Cần site_id của một website.');
        }
        if (! is_array($ideas) || ! array_is_list($ideas) || $ideas === [] || count($ideas) > self::MAX_IDEAS) {
            throw new AgentRunRefusal('action_invalid', 'Mỗi lần đề xuất từ 1 đến '.self::MAX_IDEAS.' Idea.');
        }
        $items = [];
        foreach ($ideas as $n => $idea) {
            $name = is_array($idea) && is_string($idea['name'] ?? null) ? Note::displayPhrase($idea['name']) : '';
            if ($name === '' || mb_strlen($name) > Note::MAX_SEED_TEXT_LENGTH) {
                throw new AgentRunRefusal('action_invalid', 'Idea số '.($n + 1).' cần tên từ 1 đến '.Note::MAX_SEED_TEXT_LENGTH.' ký tự.');
            }
            $items[] = [
                'key' => 'i'.($n + 1),
                'ref' => Note::MANUAL_REF_PREFIX.str_replace('-', '', (string) Str::uuid()),
                'name' => $name,
                'reason' => Str::limit(trim(is_string($idea['reason'] ?? null) ? $idea['reason'] : ''), 600, '…'),
                'dna' => Note::normalizeDnaList(array_slice(array_values(array_filter((array) ($idea['dna'] ?? []), 'is_string')), 0, 10)),
                'sources' => array_slice(array_values(array_unique(array_filter((array) ($idea['sources'] ?? []), 'is_string'))), 0, PrepareIdeaContextService::LIMITS['sources_per_idea']),
            ];
        }

        return [
            'input' => ['site_id' => $siteId, 'basis_ref' => is_string($input['basis_ref'] ?? null) ? $input['basis_ref'] : null, 'items' => $items, 'selected' => array_column($items, 'key')],
            'site_ids' => [$siteId],
        ];
    }

    public function select(string $workflow, string $action, array $input, array $keys): array
    {
        if (array_diff($keys, array_column($input['items'] ?? [], 'key')) !== []) {
            throw new AgentRunRefusal('action_invalid', 'Có Idea không thuộc đề xuất này.');
        }

        return ['selected' => array_values(array_intersect(array_column($input['items'], 'key'), $keys))] + $input;
    }

    public function preview(string $workflow, string $action, array $input, ExternalAgentManagerActor $actor): array
    {
        return $action === 'ideas-undo' ? $this->previewUndo($input, $this->notes($input['site_id'])) : $this->previewAdd($input, $this->notes($input['site_id']), $actor);
    }

    public function execute(string $workflow, string $action, string $actionRef, array $input, \Closure $agreed, ExternalAgentManagerActor $actor): array
    {
        $siteId = (int) $input['site_id'];

        return $this->receipts->write($actionRef, $workflow.'.'.$action, $siteId, $input['of'] ?? null, $actor, function () use ($action, $actionRef, $input, $agreed, $actor, $siteId): array {
            // A website without a store gets an empty one first, so that there is always a row to lock.
            $this->db()->table(self::TABLE)->insertOrIgnore(['site_id' => $siteId, 'note_items' => '[]', 'content_hash' => Store::contentHash([]), 'revision' => 0, 'updated_by' => $actor->userId, 'created_at' => now(), 'updated_at' => now()]);
            $row = $this->db()->table(self::TABLE)->where('site_id', $siteId)->lockForUpdate()->first();
            $notes = self::decode($row);
            $preview = $action === 'ideas-undo' ? $this->previewUndo($input, $notes) : $this->previewAdd($input, $notes, $actor);
            $agreed($preview);
            if ((int) $preview['count'] < 1) {
                throw new AgentRunRefusal($action === 'ideas-undo' ? 'undo_unavailable' : 'action_empty');
            }
            $result = ['site_id' => $siteId, 'domain' => $preview['site']['domain'], 'store_before' => count($notes)];
            if ($action === 'ideas-undo') {
                $gone = array_column(array_filter($preview['items'], static fn (array $i): bool => $i['verdict'] === 'removable'), 'ref');
                $notes = array_values(array_filter($notes, static fn (array $n): bool => ! in_array($n['cluster_ref'] ?? null, $gone, true)));
                // What was removed stays readable in the history, in full.
                $result += ['removed' => array_values(array_filter($preview['items'], static fn (array $i): bool => $i['verdict'] === 'removable')), 'kept' => array_values(array_filter($preview['items'], static fn (array $i): bool => $i['verdict'] !== 'removable'))];
            } else {
                $written = [];
                $items = array_column($input['items'], null, 'key');
                foreach ($preview['items'] as $p) {
                    if (! $p['writes']) {
                        continue;
                    }
                    $note = self::note($items[$p['key']]);
                    $notes[] = $note;
                    $written[] = ['key' => $p['key'], 'ref' => $note['cluster_ref'], 'name' => $p['name'], 'digest' => self::digest($note), 'reason' => $p['reason'], 'sources' => $p['sources']];
                }
                $result += ['written' => $written, 'basis' => $preview['basis'], 'action_ref' => $actionRef];
            }
            $this->db()->table(self::TABLE)->where('id', $row->id)->update([
                'note_items' => json_encode($notes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'content_hash' => Store::contentHash($notes), 'revision' => (int) $row->revision + 1, 'updated_by' => $actor->userId, 'updated_at' => now(),
            ]);

            return $result + ['count' => (int) $preview['count'], 'store_after' => count($notes), 'revision' => (int) $row->revision + 1, 'at' => now()->toIso8601String()];
        });
    }

    public function written(string $actionRef): ?array
    {
        return $this->receipts->result($actionRef);
    }

    public function seal(string $workflow, string $action, string $actionRef, ExternalAgentManagerActor $actor): ?array
    {
        return $this->receipts->seal($actionRef, $workflow.'.'.$action, $actor);
    }

    public function undoInput(string $workflow, string $action, string $actionRef, array $input, array $result): array
    {
        // From the receipt, not from what the core remembers: only what was really written can be taken back.
        $receipt = $this->receipts->result($actionRef) ?? throw new AgentRunRefusal('undo_unavailable');

        return ['site_id' => (int) $receipt['site_id'], 'of' => $actionRef, 'written_at' => (string) $receipt['at'],
            'items' => array_map(static fn (array $w): array => ['ref' => $w['ref'], 'name' => $w['name'], 'digest' => $w['digest']], $receipt['written'] ?? [])];
    }

    // ---- previews -------------------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array<string, mixed>>  $notes
     * @return array<string, mixed>
     */
    private function previewAdd(array $input, array $notes, ExternalAgentManagerActor $actor): array
    {
        $siteId = (int) $input['site_id'];
        $domains = Site::query()->whereIn('id', array_values(array_unique([$siteId, ...$actor->siteIds])))->orderBy('id')->pluck('domain', 'id')->all();
        $known = [];
        foreach ($notes as $n) {
            $known[Note::normalizeKey(self::name($n))] ??= self::name($n);
        }
        $elsewhere = [];
        foreach ($domains as $id => $domain) {
            foreach ((int) $id === $siteId ? [] : $this->notes((int) $id) as $n) {
                $elsewhere[ContentProjectKeywordGuard::key(self::name($n))][(string) $domain] = true;
            }
        }
        $sources = $this->prepare->sourcesOf($siteId, $input['basis_ref'] ?? null, array_column($input['items'], 'sources', 'key'));
        $room = max(0, Store::MAX_NOTE_ITEMS - count($notes));
        $items = [];
        $mine = [];
        $count = $duplicates = 0;
        foreach ($input['items'] as $i) {
            $key = Note::normalizeKey($i['name']);
            $chosen = in_array($i['key'], $input['selected'], true);
            [$verdict, $why] = match (true) {
                isset($known[$key]) => ['duplicate', 'Đã có trong Kho Idea của website này'],
                isset($mine[$key]) => ['repeated', 'Trùng với một Idea khác trong chính đề xuất này'],
                $chosen && $count >= $room => ['store_full', 'Kho Idea của website đã đủ '.Store::MAX_NOTE_ITEMS.' mục'],
                default => ['new', null],
            };
            $duplicates += in_array($verdict, ['duplicate', 'repeated'], true) ? 1 : 0;
            $writes = $chosen && $verdict === 'new';
            if ($writes) {
                $mine[$key] = $i['name'];
                $count++;
            }
            $notesOf = [];
            if ($verdict === 'new') {
                $near = self::near($i['name'], [...array_values($known), ...array_diff(array_values($mine), [$i['name']])]);
                if ($near !== null) {
                    $notesOf[] = 'Gần giống Idea “'.$near.'”';
                }
                $word = ContentProjectKeywordGuard::key($i['name']);
                if (isset($elsewhere[$word])) {
                    $notesOf[] = 'Cũng có trong Kho Idea của '.implode(', ', array_keys($elsewhere[$word]));
                }
                $taken = $this->guard->conflict($siteId, $i['name']);
                if ($taken !== null) {
                    $notesOf[] = $taken['source'] === 'plan' ? 'Từ khóa này đang nằm trong một kế hoạch đang mở' : 'Website đã có bài viết mới cho từ khóa này';
                }
            }
            $items[] = ['key' => $i['key'], 'name' => $i['name'], 'reason' => $i['reason'], 'dna' => array_column($i['dna'], 'phrase'), 'selected' => $chosen, 'writes' => $writes, 'verdict' => $verdict, 'why' => $why, 'notes' => $notesOf, 'sources' => $sources['items'][$i['key']] ?? []];
        }

        return [
            'kind' => 'ideas_add', 'site' => ['id' => $siteId, 'domain' => (string) ($domains[$siteId] ?? '')], 'count' => $count, 'proposed' => count($items), 'selected' => count($input['selected']), 'duplicates' => $duplicates,
            'basis' => ['state' => $sources['state'], 'basis_ref' => $sources['basis_ref'], 'missing' => $sources['missing']], 'items' => $items,
            'context' => ['store_before' => count($notes), 'store_after' => count($notes) + $count],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array<string, mixed>>  $notes
     * @return array<string, mixed>
     */
    private function previewUndo(array $input, array $notes): array
    {
        $now = [];
        foreach ($notes as $n) {
            $now[(string) ($n['cluster_ref'] ?? '')] = $n;
        }
        $there = array_filter($input['items'], static fn (array $i): bool => isset($now[$i['ref']]));
        $used = $this->usage->of((int) $input['site_id'], array_column($there, 'name', 'ref'), Carbon::parse($input['written_at'])->setTimezone((string) config('app.timezone')));
        $before = [];
        foreach ($this->receipts->following((string) $input['of']) as $r) {
            foreach ($r['removed'] ?? [] as $gone) {
                $before[$gone['ref']] = true;
            }
        }
        $items = [];
        foreach ($input['items'] as $i) {
            [$verdict, $why] = match (true) {
                isset($before[$i['ref']]) => ['undone', 'Đã hoàn tác trước đó'],
                ! isset($now[$i['ref']]) => ['gone', 'Không còn trong Kho Idea'],
                isset($used[$i['ref']]) => ['used', Str::ucfirst($used[$i['ref']])],
                self::digest($now[$i['ref']]) !== $i['digest'] => ['changed', 'Đã được chỉnh sửa sau khi lưu'],
                default => ['removable', null],
            };
            $items[] = ['ref' => $i['ref'], 'name' => $i['name'], 'verdict' => $verdict, 'why' => $why];
        }
        $count = count(array_filter($items, static fn (array $i): bool => $i['verdict'] === 'removable'));

        return [
            'kind' => 'ideas_undo', 'site' => ['id' => (int) $input['site_id'], 'domain' => (string) Site::query()->whereKey($input['site_id'])->value('domain')], 'count' => $count, 'written' => count($items), 'kept' => count($items) - $count, 'items' => $items,
            'context' => ['store_before' => count($notes), 'store_after' => count($notes) - $count],
        ];
    }

    // ---- notes ----------------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $item @return array<string, mixed> as the Web keeps it, so that saving the store there changes nothing in it */
    private static function note(array $item): array
    {
        return Note::normalizeNoteItem(['source_type' => Note::SOURCE_TYPE_MANUAL_SEED, 'cluster_ref' => $item['ref'], 'cluster_name_snapshot' => $item['name'], 'seed_text' => $item['name'], 'dna' => $item['dna'], 'target_dna_count' => 1, 'target_mode' => 'manual'])
            ?? throw new AgentRunRefusal('action_invalid');
    }

    /** @param array<string, mixed> $note */
    private static function digest(array $note): string
    {
        return Store::contentHash([$note]);
    }

    /** @param array<string, mixed> $note */
    private static function name(array $note): string
    {
        return (string) (($note['cluster_name_snapshot'] ?? '') ?: ($note['seed_text'] ?? ''));
    }

    /** @return list<array<string, mixed>> */
    private function notes(int $siteId): array
    {
        return self::decode($this->db()->table(self::TABLE)->where('site_id', $siteId)->first());
    }

    /** @return list<array<string, mixed>> */
    private static function decode(?object $row): array
    {
        return array_values(array_filter((array) json_decode((string) ($row->note_items ?? '[]'), true), 'is_array'));
    }

    /**
     * The closest name that says nearly the same: the same words without accents, or at least three quarters of them.
     *
     * @param  list<string>  $names
     */
    private static function near(string $name, array $names): ?string
    {
        $words = static fn (string $s): array => array_values(array_unique(array_filter(explode(' ', PlanningCandidatePoolService::fold($s)))));
        $mine = $words($name);
        $best = [0.0, null];
        foreach ($names as $other) {
            $theirs = $words($other);
            $all = count(array_unique([...$mine, ...$theirs]));
            $same = $all > 0 ? count(array_intersect($mine, $theirs)) / $all : 0.0;
            if ($same >= 0.75 && $same > $best[0]) {
                $best = [$same, $other];
            }
        }

        return $best[1];
    }

    private function db(): Connection
    {
        return DB::connection(self::C);
    }
}
