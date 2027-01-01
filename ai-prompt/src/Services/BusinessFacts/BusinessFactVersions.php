<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\BusinessFacts;

use App\Models\Site;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Stores the facts of a business and says which ones a website uses. Every save is a new version; older ones stay.
 *
 * A website belongs to a business only because somebody chose it: never because of its industry or its account. A
 * business is visible inside its account only, to people who may see at least one of its websites, and is changed only
 * by somebody who may see all of them.
 */
final class BusinessFactVersions
{
    private const C = 'omi_seo_ai';

    private const VERSIONS = 'seo_business_fact_versions';

    private const SITES = 'seo_business_fact_sites';

    private static bool $ready = false;

    public static function ready(): bool
    {
        try {
            return self::$ready = self::$ready || Schema::connection(self::C)->hasTable(self::SITES);
        } catch (\Throwable) {
            return false;
        }
    }

    /** ready() answers false for a table that is not there and for a broken connection alike: ask again, loudly. */
    private static function stored(): bool
    {
        return self::ready() || Schema::connection(self::C)->hasTable(self::SITES);
    }

    /**
     * forSite() for a caller that must go on whatever happens: one read, and it says which of the three it was. Nobody
     * may show `unreadable` as "this website has no confirmed facts".
     *
     * @return array{status: 'ok'|'missing'|'unreadable', facts: ?array{ref: string, key: string, name: string, version: int, facts: list<array<string, mixed>>}}
     */
    public function read(?Site $site): array
    {
        try {
            $facts = $this->forSite($site);
        } catch (\Throwable $e) {
            Log::error('business_facts.read_failed', ['site_id' => $site?->id, 'error' => $e->getMessage()]);

            return ['status' => 'unreadable', 'facts' => null];
        }

        return ['status' => $facts === null ? 'missing' : 'ok', 'facts' => $facts];
    }

    /**
     * The facts a website uses now, or null: no business chosen, or the website changed its account since.
     * Throws when they could not be read.
     *
     * @return array{ref: string, key: string, name: string, version: int, facts: list<array<string, mixed>>}|null
     */
    public function forSite(?Site $site): ?array
    {
        if ($site === null || ! self::stored()) {
            return null;
        }
        $db = DB::connection(self::C);
        $link = $db->table(self::SITES)->where('site_id', (int) $site->id)->first();
        if ($link === null || (int) $link->account_owner_id !== (int) $site->user_id) {
            return null;
        }
        $row = $db->table(self::VERSIONS)->where('account_owner_id', $link->account_owner_id)->where('business_key', $link->business_key)->where('status', 'active')->orderByDesc('version')->first();
        if ($row === null) {
            return null;
        }

        return [
            'ref' => $row->business_key.'@'.$row->version, 'key' => (string) $row->business_key, 'name' => (string) $row->name, 'version' => (int) $row->version,
            'facts' => BusinessFacts::forSite(self::decode($row->facts), (int) $site->id),
        ];
    }

    /**
     * Prompt variables of a website; empty when it has no confirmed facts, so its prompts stay exactly as they were.
     * A broken read must not stop a writer from working: it is logged, and {@see read()} tells it from "no facts".
     *
     * @return array{business_facts?: string, business_facts_ref?: string}
     */
    public function promptVariables(?Site $site): array
    {
        $mine = $this->read($site)['facts'];
        $text = $mine === null ? '' : BusinessFacts::promptText($mine['ref'], $mine['facts']);

        return $text === '' ? [] : ['business_facts' => $text, 'business_facts_ref' => $mine['ref']];
    }

    /**
     * @param  list<int>  $siteIds  websites the reader may see
     * @return list<array<string, mixed>>
     */
    public function all(int $ownerId, array $siteIds): array
    {
        if ($ownerId <= 0 || ! self::stored()) {
            return [];
        }
        $rows = DB::connection(self::C)->table(self::VERSIONS)->where('account_owner_id', $ownerId)->where('status', 'active')->orderBy('name')->get();

        return array_values(array_filter(array_map(fn (object $r): ?array => $this->visible($ownerId, (string) $r->business_key, $siteIds) ? $this->present($r, $siteIds) : null, $rows->all())));
    }

    /**
     * @param  list<int>  $siteIds
     * @return list<array<string, mixed>> newest first
     */
    public function history(int $ownerId, string $key, array $siteIds): array
    {
        if (! self::stored() || ! $this->visible($ownerId, $key, $siteIds)) {
            throw new RuntimeException('BUSINESS_NOT_FOUND: Không có doanh nghiệp này.', 404);
        }

        return DB::connection(self::C)->table(self::VERSIONS)->where('account_owner_id', $ownerId)->where('business_key', $key)->orderByDesc('version')->limit(100)->get()
            ->map(fn (object $r): array => $this->present($r, $siteIds))->all();
    }

    /**
     * Saves a new version. key '' = a new business. expected_version is the version the person was looking at.
     *
     * @param  array{key?: string, name?: string, site_ids?: list<int>, facts?: list<array<string, mixed>>, expected_version?: int, note?: string}  $input
     * @param  list<int>  $actorSites  websites the person may see
     * @return array<string, mixed> the stored version, with created = false when nothing had changed
     */
    public function save(int $ownerId, array $input, int $actorId, array $actorSites): array
    {
        if (! self::stored()) {
            throw new RuntimeException('BUSINESS_FACTS_NOT_READY: Máy chủ chưa có bảng dữ kiện doanh nghiệp.', 409);
        }
        if ($ownerId <= 0) {
            throw new RuntimeException('BUSINESS_FORBIDDEN: Tài khoản này không có chủ sở hữu để gắn doanh nghiệp.', 403);
        }
        $name = trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($input['name'] ?? ''))) ?? '');
        if ($name === '' || mb_strlen($name) > 160) {
            throw new InvalidArgumentException('BUSINESS_FACT_INVALID: Tên doanh nghiệp cần từ 1 đến 160 ký tự.');
        }
        $sites = array_values(array_unique(array_map('intval', (array) ($input['site_ids'] ?? []))));
        sort($sites);
        $new = trim((string) ($input['key'] ?? '')) === '';
        if ($sites === [] && $new) {
            throw new InvalidArgumentException('BUSINESS_FACT_INVALID: Chọn ít nhất một website.');
        }
        $this->assertSites($ownerId, $sites, $actorSites);
        $facts = BusinessFacts::validated((array) ($input['facts'] ?? []), $sites);
        $key = $new ? mb_substr(Str::slug($name) ?: 'doanh-nghiep', 0, 80) : (string) $input['key'];
        $expected = $new ? 0 : (int) ($input['expected_version'] ?? 0);
        $note = trim((string) ($input['note'] ?? ''));

        try {
            return DB::connection(self::C)->transaction(function () use ($ownerId, $key, $name, $sites, $facts, $expected, $note, $actorId, $actorSites, $new): array {
                $db = DB::connection(self::C);
                $now = $db->table(self::VERSIONS)->where('account_owner_id', $ownerId)->where('business_key', $key)->orderByDesc('version')->lockForUpdate()->first();
                if ($new && $now !== null) {
                    throw new RuntimeException('BUSINESS_EXISTS: Đã có doanh nghiệp tên này. Mở doanh nghiệp đó để cập nhật.', 409);
                }
                if (! $new && ($now === null || ! $this->visible($ownerId, $key, $actorSites))) {
                    throw new RuntimeException('BUSINESS_NOT_FOUND: Không có doanh nghiệp này.', 404);
                }
                if ((int) ($now->version ?? 0) !== $expected) {
                    throw self::stale();
                }
                $bound = array_map('intval', $db->table(self::SITES)->where('account_owner_id', $ownerId)->where('business_key', $key)->orderBy('site_id')->pluck('site_id')->all());
                if (array_diff($bound, $actorSites) !== []) {
                    throw new RuntimeException('BUSINESS_FORBIDDEN: Doanh nghiệp này có website ngoài phạm vi của bạn nên bạn chỉ xem được.', 403);
                }
                $facts = self::stamped($facts, $now !== null ? self::decode($now->facts) : [], $actorId);
                if ($now !== null && $now->name === $name && $bound === $sites && self::same($facts, self::decode($now->facts))) {
                    return ['created' => false] + $this->present($now, $actorSites);
                }
                if ($now !== null) {
                    $db->table(self::VERSIONS)->where('id', $now->id)->update(['status' => 'superseded', 'superseded_at' => now(), 'updated_at' => now()]);
                }
                $id = $db->table(self::VERSIONS)->insertGetId([
                    'account_owner_id' => $ownerId, 'business_key' => $key, 'name' => $name, 'version' => $expected + 1, 'status' => 'active',
                    'facts' => json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'site_ids' => json_encode($sites),
                    'change_note' => $note === '' ? null : mb_substr($note, 0, 1000), 'confirmed_by' => $actorId, 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
                $db->table(self::SITES)->whereIn('site_id', array_diff($bound, $sites))->where('account_owner_id', $ownerId)->where('business_key', $key)->delete();
                foreach (array_diff($sites, $bound) as $siteId) { // in ascending order: two saves cannot wait for each other
                    $db->table(self::SITES)->insert(['site_id' => $siteId, 'account_owner_id' => $ownerId, 'business_key' => $key, 'created_at' => now(), 'updated_at' => now()]);
                }

                return ['created' => true] + $this->present($db->table(self::VERSIONS)->find($id), $actorSites);
            });
        } catch (UniqueConstraintViolationException $e) {
            // Somebody else was first: with the same version, or with one of the websites.
            throw str_contains($e->getMessage(), 'seo_bf_versions') ? self::stale()
                : new RuntimeException('SITE_ALREADY_BOUND: Có website đang dùng dữ kiện của doanh nghiệp khác. Bỏ website khỏi doanh nghiệp đó trước.', 409);
        }
    }

    /**
     * Whoever may see one of its websites. A business without websites is judged by those it had.
     *
     * @param  list<int>  $siteIds
     */
    private function visible(int $ownerId, string $key, array $siteIds): bool
    {
        $of = static fn (string $table) => DB::connection(self::C)->table($table)->where('account_owner_id', $ownerId)->where('business_key', $key);
        $bound = $of(self::SITES)->pluck('site_id')->all() ?: $of(self::VERSIONS)->pluck('site_ids')->flatMap(self::decode(...))->all();

        return array_intersect(array_map('intval', $bound), $siteIds) !== [];
    }

    /**
     * @param  list<int>  $sites
     * @param  list<int>  $actorSites
     */
    private function assertSites(int $ownerId, array $sites, array $actorSites): void
    {
        if (array_diff($sites, $actorSites) !== [] || Site::query()->whereIn('id', $sites)->where('user_id', $ownerId)->count() !== count($sites)) {
            throw new RuntimeException('BUSINESS_FORBIDDEN: Có website ngoài phạm vi của bạn.', 403);
        }
    }

    /**
     * Who confirmed each value, and when. A value that did not change keeps the person who confirmed it.
     *
     * @param  list<array<string, mixed>>  $facts
     * @param  list<array<string, mixed>>  $before
     * @return list<array<string, mixed>>
     */
    private static function stamped(array $facts, array $before, int $actorId): array
    {
        $old = array_column($before, null, 'id');

        return array_map(static function (array $f) use ($old, $actorId): array {
            if ($f['status'] !== 'confirmed') {
                return $f;
            }
            $was = $old[$f['id']] ?? null;
            $kept = $was !== null && isset($was['confirmed_by']) && self::same([$f], [$was]);

            return $f + ['confirmed_by' => $kept ? $was['confirmed_by'] : $actorId, 'confirmed_at' => $kept ? $was['confirmed_at'] : now()->toIso8601String()];
        }, $facts);
    }

    /**
     * @param  list<array<string, mixed>>  $a
     * @param  list<array<string, mixed>>  $b
     */
    private static function same(array $a, array $b): bool
    {
        $core = static function (array $facts): array {
            $rows = array_map(static fn (array $f): string => (string) json_encode([$f['id'], $f['kind'], $f['value'], $f['condition'], $f['site_ids'], $f['mode'], $f['status']], JSON_UNESCAPED_UNICODE), $facts);
            sort($rows);

            return $rows;
        };

        return $core($a) === $core($b);
    }

    private static function stale(): RuntimeException
    {
        return new RuntimeException('BUSINESS_FACTS_STALE: Có người vừa lưu bản mới hơn. Tải lại để xem bản đó rồi sửa tiếp.', 409);
    }

    /**
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    private function present(object $row, array $siteIds): array
    {
        $facts = self::decode($row->facts);
        $sites = array_map('intval', self::decode($row->site_ids));

        return [
            'key' => (string) $row->business_key, 'name' => (string) $row->name, 'version' => (int) $row->version, 'status' => (string) $row->status,
            'site_ids' => array_values(array_intersect($sites, $siteIds)), 'other_sites' => count(array_diff($sites, $siteIds)),
            'facts' => $facts, 'counts' => BusinessFacts::counts($facts), 'change_note' => $row->change_note,
            'confirmed_by' => (int) $row->confirmed_by, 'confirmed_at' => (string) $row->confirmed_at, 'superseded_at' => $row->superseded_at,
        ];
    }

    /** @return list<mixed> */
    private static function decode(mixed $json): array
    {
        return array_values((array) json_decode((string) $json, true));
    }
}
