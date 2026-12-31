<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Feature;

use App\Models\Site;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\AiPrompt\Services\SiteDomainPromptContextService as Knowledge;
use Omnichannel\Addons\SiteSync\Services\Reconciliation\SiteSyncBatchReconciler;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/** A writer that changes one site field must leave the others as they are; a field cleared on purpose stays cleared. */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class SiteKnowledgeFieldsDatabaseLaneTest extends TestCase
{
    private const FULL = [
        'tone' => 'thân thiện', 'company_short_identity' => 'Xưởng Lane', 'short_description' => 'Mô tả gốc.', 'cta_intro' => 'Mời liên hệ.',
        'phones' => [['value' => '0900000001']], 'emails' => [['value' => 'a@lane.test']],
        'socials' => [['network' => 'facebook', 'url' => 'https://facebook.com/lane']], 'address' => '1 Đường Thử',
        'cta' => [], 'links' => [['keyword' => 'balo', 'link' => 'https://lane.test/balo']],
    ];

    protected function setUp(): void
    {
        if (getenv('PG_LANE') !== '1' && getenv('MYSQL_LANE') !== '1') {
            $this->markTestSkipped('Database lane disabled (PG_LANE=1 or MYSQL_LANE=1).');
        }
        parent::setUp();
        $pg = getenv('PG_LANE') === '1';
        $env = static fn (string $k, string $d = ''): string => (string) (getenv(($pg ? 'PG_LANE_' : 'MYSQL_LANE_').$k) ?: $d);
        $base = $pg
            ? ['driver' => 'pgsql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '5432'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'prefer']
            : ['driver' => 'mysql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '3306'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];
        Config::set('database.connections.mysql', $base + ['database' => $env('CORE_DB')]);
        Config::set('database.connections.omi_seo_ai', $base + ['database' => $env('SEO_DB')]);
        Config::set('database.core_connection', 'mysql');
        DB::purge('mysql');
        DB::purge('omi_seo_ai');
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', 'omi_seo_ai']);
        DB::connection('mysql')->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (getenv('PG_LANE') === '1' || getenv('MYSQL_LANE') === '1') {
            while (DB::connection('mysql')->transactionLevel() > 0) {
                DB::connection('mysql')->rollBack();
            }
        }
        parent::tearDown();
    }

    /** @param array<string, mixed> $fields */
    private function site(array $fields = []): Site
    {
        $db = DB::connection('mysql');
        $user = (int) $db->table('users')->insertGetId(['name' => 'Lane', 'email' => uniqid('lane').'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $site = Site::query()->findOrFail($db->table('sites')->insertGetId(['user_id' => $user, 'domain' => uniqid('lane').'.test', 'created_at' => now(), 'updated_at' => now()]));
        app(Knowledge::class)->saveForSite($site, $fields + self::FULL);

        return $site;
    }

    /** @return array<string, mixed> */
    private function stored(Site $site): array
    {
        return (array) json_decode((string) $site->getMeta(Knowledge::META_KEY), true);
    }

    public function test_adding_a_blank_cta_type_changes_only_the_cta_list(): void
    {
        $site = $this->site();
        $before = $this->stored($site);
        $this->assertSame(['zalo'], app(Knowledge::class)->addBlankCtaTypes($site, ['zalo']));
        $after = $this->stored($site);
        $this->assertSame('Xưởng Lane', $after['company_short_identity'] ?? null);
        $this->assertContains(['type' => 'zalo', 'value' => ''], $after['cta']);
        unset($before['cta'], $after['cta']);
        $this->assertEqualsCanonicalizing($before, $after);
    }

    public function test_a_site_without_stored_fields_can_get_a_blank_cta_type(): void
    {
        $site = $this->site();
        $site->metas()->delete();
        app(Knowledge::class)->addBlankCtaTypes($site, ['zalo']);
        $this->assertSame([['type' => 'zalo', 'value' => '']], $this->stored($site)['cta']);
        $this->assertSame('', $this->stored($site)['company_short_identity']);
    }

    public function test_site_sync_fills_an_empty_field_and_keeps_the_others(): void
    {
        $site = $this->site(['short_description' => '']);
        app(SiteSyncBatchReconciler::class)->applyProfileSuggestOnly($site, ['short_description' => 'Mô tả WordPress.'], [
            ['type' => 'phone', 'value' => '0999999999'], ['type' => 'email', 'value' => 'a@lane.test'],
        ]);
        $r = app(Knowledge::class)->getRawPayloadForSite($site);
        $this->assertSame('Mô tả WordPress.', $r['short_description']);
        foreach (['tone', 'company_short_identity', 'cta_intro', 'phones', 'emails', 'socials', 'address', 'links'] as $key) {
            $this->assertSame(self::FULL[$key], $r[$key], $key);
        }
        $this->assertSame([['type' => 'phone', 'value' => '0999999999']], json_decode((string) $site->getMeta(SiteSyncBatchReconciler::META_PROFILE_SUGGEST), true)['contacts']);
    }

    public function test_site_sync_fills_contacts_only_when_the_site_has_none(): void
    {
        $site = $this->site(['phones' => [], 'emails' => []]);
        app(SiteSyncBatchReconciler::class)->applyProfileSuggestOnly($site, null, [
            ['type' => 'phone', 'value' => '0911'], ['type' => 'phone', 'value' => '0911'], ['type' => 'phone', 'value' => '0922'],
        ]);
        $this->assertSame([['value' => '0911'], ['value' => '0922']], app(Knowledge::class)->getRawPayloadForSite($site)['phones']);
        $this->assertSame('Xưởng Lane', $this->stored($site)['company_short_identity']);
    }

    public function test_a_field_that_was_not_sent_is_kept_and_a_cleared_one_is_cleared(): void
    {
        $svc = app(Knowledge::class);
        $site = $this->site();
        $svc->addBlankCtaTypes($site, ['zalo']);
        $svc->saveForSite($site, ['short_description' => 'Mới.']);
        $r = $svc->getRawPayloadForSite($site);
        $this->assertSame('Mới.', $r['short_description']);
        foreach (['tone', 'company_short_identity', 'cta_intro', 'phones', 'emails', 'socials', 'address', 'links'] as $key) {
            $this->assertSame(self::FULL[$key], $r[$key], $key);
        }

        $svc->saveForSite($site, ['company_short_identity' => '', 'phones' => [], 'socials' => [], 'address' => '']);
        $r = $svc->getRawPayloadForSite($site);
        $this->assertSame(['', [], [], ''], [$r['company_short_identity'], $r['phones'], $r['socials'], $r['address']]);
        $this->assertSame(['Mới.', self::FULL['emails'], self::FULL['links']], [$r['short_description'], $r['emails'], $r['links']]);
    }

    public function test_the_global_cta_intro_is_not_copied_into_the_site(): void
    {
        $site = $this->site(['cta_intro' => '']);
        app(Knowledge::class)->saveForSite($site, ['tone' => 'khác']);
        app(Knowledge::class)->addBlankCtaTypes($site, ['zalo']);
        $this->assertSame('', $this->stored($site)['cta_intro']);
    }

    public function test_older_callers_can_still_send_contacts_as_slots_and_cta_rows(): void
    {
        $site = $this->site();
        app(Knowledge::class)->saveForSite($site, ['phone_1' => '0933', 'cta' => [['type' => 'address', 'value' => '2 Đường Thử']]]);
        $r = app(Knowledge::class)->getRawPayloadForSite($site);
        $this->assertSame([[['value' => '0933']], '2 Đường Thử', self::FULL['emails'], self::FULL['socials']], [$r['phones'], $r['address'], $r['emails'], $r['socials']]);
    }
}
