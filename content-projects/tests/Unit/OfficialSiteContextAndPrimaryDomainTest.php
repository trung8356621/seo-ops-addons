<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use App\Models\Site;
use App\Models\SiteMeta;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationSiteContextService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\IndustryContextNativeService;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordWorkspaceLanguageScope;
use Omnichannel\Addons\Seo\Services\Access\SeoAccessSiteKnowledgeComposer;
use Omnichannel\Addons\Seo\Services\SeoMainDomainService;
use Tests\TestCase;

/**
 * Official Site Context completeness + Primary Domain (seo_is_main) scoped to Agent authorized sites.
 */
final class OfficialSiteContextAndPrimaryDomainTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Config::set('database.core_connection', config('database.default'));
        $this->bootMinimalSchema();
    }

    public function test_language_scope_import_resolves_search_intelligence_class(): void
    {
        self::assertTrue(class_exists(KeywordWorkspaceLanguageScope::class));
        $variants = KeywordWorkspaceLanguageScope::variantsForCode('vi');
        self::assertIsArray($variants);
        self::assertContains('vi', $variants);
        $ref = new \ReflectionClass(FoundationSiteContextService::class);
        $src = file_get_contents($ref->getFileName() ?: '');
        self::assertStringContainsString(
            'Omnichannel\\Addons\\SearchIntelligence\\Support\\KeywordWorkspace\\KeywordWorkspaceLanguageScope',
            (string) $src,
        );
        self::assertStringNotContainsString(
            'Omnichannel\\Addons\\SearchFoundation\\Support\\KeywordWorkspace\\KeywordWorkspaceLanguageScope',
            (string) $src,
        );
    }

    public function test_scoped_ecosystem_resolves_main_inside_authorized_scope_only(): void
    {
        $owner = User::query()->create(['name' => 'O2', 'email' => 'o2-main@example.test', 'password' => bcrypt('x')]);
        $other = User::query()->create(['name' => 'O12', 'email' => 'o12-main@example.test', 'password' => bcrypt('x')]);
        $s1 = $this->site((int) $owner->id, 'a.test');
        $s5 = $this->site((int) $owner->id, 'mayhopphat.test');
        $sForeign = $this->site((int) $other->id, 'other-owner.test');
        SiteMeta::query()->create(['site_id' => $s5->id, 'meta_key' => SeoMainDomainService::META_KEY, 'meta_value' => '1']);
        SiteMeta::query()->create(['site_id' => $sForeign->id, 'meta_key' => SeoMainDomainService::META_KEY, 'meta_value' => '1']);

        $svc = app(SeoMainDomainService::class);
        $inScope = $svc->scopedEcosystem((int) $owner->id, [(int) $s1->id, (int) $s5->id], (int) $s1->id);
        self::assertSame('configured', $inScope['status']);
        self::assertSame((int) $s5->id, $inScope['primary_site_id']);
        self::assertSame('mayhopphat.test', $inScope['primary_domain']);
        self::assertFalse($inScope['current_site_is_primary']);
        self::assertCount(2, $inScope['sites']);
        $roles = collect($inScope['sites'])->keyBy('site_id');
        self::assertSame('supporting', $roles[(int) $s1->id]['role']);
        self::assertSame('main', $roles[(int) $s5->id]['role']);

        $outOfScope = $svc->scopedEcosystem((int) $owner->id, [(int) $s1->id], (int) $s1->id);
        self::assertSame('out_of_scope', $outOfScope['status']);
        self::assertNull($outOfScope['primary_site_id']);
        self::assertNull($outOfScope['primary_domain']);
        self::assertSame([(int) $s1->id], array_column($outOfScope['sites'], 'site_id'));
        self::assertStringNotContainsString('mayhopphat', json_encode($outOfScope, JSON_THROW_ON_ERROR));

        $otherCtx = $svc->scopedEcosystem((int) $other->id, [(int) $sForeign->id], (int) $sForeign->id);
        self::assertSame('configured', $otherCtx['status']);
        self::assertSame('other-owner.test', $otherCtx['primary_domain']);
        self::assertNotSame($inScope['primary_domain'], $otherCtx['primary_domain']);
    }

    public function test_site_summaries_keep_website_type_when_primary_language_is_set(): void
    {
        $owner = User::query()->create(['name' => 'O', 'email' => 'o-ctx@example.test', 'password' => bcrypt('x')]);
        $site = $this->site((int) $owner->id, 'with-lang.test');
        SiteMeta::query()->create(['site_id' => $site->id, 'meta_key' => 'seo_domain_type', 'meta_value' => 'production']);
        SiteMeta::query()->create(['site_id' => $site->id, 'meta_key' => 'seo_primary_language', 'meta_value' => 'vi']);
        SiteMeta::query()->create(['site_id' => $site->id, 'meta_key' => SeoMainDomainService::META_KEY, 'meta_value' => '1']);

        $knowledge = \Mockery::mock(SeoAccessSiteKnowledgeComposer::class);
        $knowledge->shouldReceive('compose')->andReturn([
            'available' => true,
            'identity' => [
                'domain' => 'with-lang.test',
                'website_type' => 'production',
                'company_short_identity' => 'May Hop Phat',
                'short_description' => 'May balo',
                'cms' => 'wordpress',
            ],
            'writing_context' => ['business_summary' => 'May balo'],
            'important_pages' => ['total' => 0, 'items' => []],
            'content_distribution' => ['available' => false],
        ]);
        $this->app->instance(SeoAccessSiteKnowledgeComposer::class, $knowledge);

        $native = app(IndustryContextNativeService::class);
        $out = $native->siteSummaries([(int) $site->id]);
        $row = $out['items'][0];
        self::assertSame('production', $row['website_type']);
        self::assertSame('May Hop Phat', $row['company']);
        self::assertSame('vi', $row['primary_language']);
        self::assertTrue($row['is_primary_domain']);
        self::assertSame('main', $row['ecosystem_role']);
        // Primary-language sites must not collapse to domain-only (the VPS class-not-found bug).
        self::assertNotNull($row['website_type_label']);
        self::assertSame('configured', $out['primary_domain']['status'] ?? null);
        self::assertSame('with-lang.test', $out['primary_domain']['primary_domain'] ?? null);
    }

    public function test_compose_records_component_errors_without_zeroing_website_type(): void
    {
        $owner = User::query()->create(['name' => 'O', 'email' => 'o-know@example.test', 'password' => bcrypt('x')]);
        $site = $this->site((int) $owner->id, 'partial.test');
        SiteMeta::query()->create(['site_id' => $site->id, 'meta_key' => 'seo_domain_type', 'meta_value' => 'production']);

        $knowledge = \Mockery::mock(SeoAccessSiteKnowledgeComposer::class);
        $knowledge->shouldReceive('compose')->andThrow(new \RuntimeException('knowledge unavailable'));
        $this->app->instance(SeoAccessSiteKnowledgeComposer::class, $knowledge);

        $ctx = app(FoundationSiteContextService::class)->compose((int) $site->id, [(int) $site->id]);
        self::assertNotEmpty($ctx['composition_errors']);
        self::assertSame('knowledge unavailable', $ctx['composition_errors'][0]['message'] ?? null);
        self::assertSame('production', $ctx['website_type']);
        self::assertFalse($ctx['available']);
        self::assertArrayHasKey('primary_domain', $ctx);
    }

    private function site(int $userId, string $domain): Site
    {
        return Site::query()->create([
            'user_id' => $userId,
            'domain' => $domain,
            'name' => $domain,
            'status' => 'active',
        ]);
    }

    private function bootMinimalSchema(): void
    {
        $schema = Schema::connection(config('database.default'));
        foreach (['site_meta', 'sites', 'users'] as $table) {
            if ($schema->hasTable($table)) {
                $schema->drop($table);
            }
        }
        $schema->create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
        });
        $schema->create('sites', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('domain');
            $table->string('name')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        $schema->create('site_meta', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id')->index();
            $table->string('meta_key');
            $table->text('meta_value')->nullable();
            $table->timestamps();
        });
    }
}
