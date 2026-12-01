<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Filament\Resources\ArticleResource\Pages\EditArticle;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleEditorPersistService;
use Omnichannel\Addons\Content\Support\ArticleEditorSaveContext;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectArticleOwnerSyncService;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\RewriteArticleOwnershipPolicy;
use ReflectionClass;
use Tests\TestCase;

/**
 * E2E Run #58 blocker: Rewrite articles #3089 / #3196 ended up owned by the user who ran the generator.
 * Every writer of articles.user_id must keep the original owner for Rewrite and keep the old
 * behaviour (actor becomes owner) for Create / Improve.
 */
final class RewriteArticleOwnershipWritersTest extends TestCase
{
    private const MANAGER = 7;

    private const ORIGINAL_OWNER = 10;

    protected function setUp(): void
    {
        parent::setUp();
        $seo = Schema::connection('omi_seo_ai');
        foreach (['seo_project_tasks', 'articles', 'article_meta', 'wordpress_article_links'] as $t) {
            $seo->dropIfExists($t);
        }
        $seo->create('wordpress_article_links', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->unsignedBigInteger('wp_post_id')->nullable();
            $t->timestamps();
        });
        $seo->create('seo_project_tasks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id')->nullable();
            $t->unsignedBigInteger('article_id')->nullable();
            $t->string('type', 32)->nullable();
            $t->string('status', 32)->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $seo->create('articles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('title')->nullable();
            $t->string('slug')->nullable();
            $t->longText('body')->nullable();
            $t->string('status')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $seo->create('article_meta', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('meta_key');
            $t->text('meta_value')->nullable();
            $t->timestamps();
        });

        // #3089 owned by a writer, #3196 owned by "Hệ thống" (NULL), #3114 legacy label, #4000 Create, #5000 Improve.
        foreach ([3089 => self::ORIGINAL_OWNER, 3196 => null, 3114 => self::ORIGINAL_OWNER, 4000 => self::ORIGINAL_OWNER, 5000 => self::ORIGINAL_OWNER] as $id => $owner) {
            DB::connection('omi_seo_ai')->table('articles')->insert([
                'id' => $id, 'site_id' => 3, 'user_id' => $owner, 'title' => 'Bài '.$id, 'body' => '<p>old body '.$id.'</p>', 'status' => 'draft',
            ]);
        }
        DB::connection('omi_seo_ai')->table('seo_project_tasks')->insert([
            ['project_id' => 2523, 'article_id' => 3089, 'type' => 'rewrite', 'status' => 'completed'],
            ['project_id' => 2523, 'article_id' => 3196, 'type' => 'rewrite', 'status' => 'pending'],
            ['project_id' => 2523, 'article_id' => 3114, 'type' => 'Viết lại (Sửa bài lỗi)', 'status' => 'pending'],
            ['project_id' => 2523, 'article_id' => 4000, 'type' => 'create', 'status' => 'completed'],
            ['project_id' => 2523, 'article_id' => 5000, 'type' => 'improve', 'status' => 'completed'],
        ]);

        Auth::setUser(new GenericUser(['id' => self::MANAGER]));
    }

    public function test_policy_preserves_owner_only_for_rewrite_articles(): void
    {
        self::assertTrue(RewriteArticleOwnershipPolicy::preservesOwner(3089));
        self::assertTrue(RewriteArticleOwnershipPolicy::preservesOwner(3196));
        self::assertTrue(RewriteArticleOwnershipPolicy::preservesOwner(3114), 'Legacy Rewrite label.');
        self::assertFalse(RewriteArticleOwnershipPolicy::preservesOwner(4000), 'Create keeps owner sync.');
        self::assertFalse(RewriteArticleOwnershipPolicy::preservesOwner(5000), 'Improve keeps owner sync.');
        self::assertFalse(RewriteArticleOwnershipPolicy::preservesOwner(0));

        self::assertSame(['body' => 'x'], RewriteArticleOwnershipPolicy::withOwner(['body' => 'x', 'user_id' => 1], 3196, self::MANAGER));
        self::assertSame(['body' => 'x', 'user_id' => self::MANAGER], RewriteArticleOwnershipPolicy::withOwner(['body' => 'x'], 4000, self::MANAGER));
        self::assertSame(SeoProjectArticleOwnerSyncService::REWRITE_TYPES, RewriteArticleOwnershipPolicy::REWRITE_TYPES);
    }

    /**
     * article.content.update (workflow final save, action branch), editor save and AI history apply
     * all go through writeArticleRow.
     */
    public function test_write_article_row_keeps_rewrite_owner_and_sets_actor_for_create(): void
    {
        $persist = app(ArticleEditorPersistService::class);

        foreach ([3089 => self::ORIGINAL_OWNER, 3196 => null] as $id => $expectedOwner) {
            $article = SeoArticle::query()->findOrFail($id);
            $persist->writeArticleRow($article, $this->saveContext('Rewrite '.$id), $this->longBody('rewrite '.$id));

            $row = DB::connection('omi_seo_ai')->table('articles')->find($id);
            self::assertStringContainsString('rewrite '.$id, (string) $row->body, 'Body is written.');
            self::assertSame($expectedOwner, $row->user_id !== null ? (int) $row->user_id : null, 'Rewrite owner unchanged for #'.$id);
        }

        $create = SeoArticle::query()->findOrFail(4000);
        $persist->writeArticleRow($create, $this->saveContext('Create'), $this->longBody('create'));
        self::assertSame(self::MANAGER, (int) DB::connection('omi_seo_ai')->table('articles')->where('id', 4000)->value('user_id'), 'Create unchanged: actor becomes owner.');
    }

    public function test_edit_form_save_keeps_rewrite_owner_and_sets_actor_for_create(): void
    {
        $page = (new ReflectionClass(EditArticle::class))->newInstanceWithoutConstructor();
        $method = (new ReflectionClass(EditArticle::class))->getMethod('mutateFormDataBeforeSave');
        $method->setAccessible(true);

        $page->record = SeoArticle::query()->findOrFail(3196);
        self::assertSame(['title' => 'X'], $method->invoke($page, ['title' => 'X']));

        $page->record = SeoArticle::query()->findOrFail(4000);
        self::assertSame(['title' => 'X', 'user_id' => self::MANAGER], $method->invoke($page, ['title' => 'X']));
    }

    private function saveContext(string $title): ArticleEditorSaveContext
    {
        return new ArticleEditorSaveContext($title, '', 'post', 'draft', 'public', '', '', '', '', '', '', '');
    }

    private function longBody(string $marker): string
    {
        return '<h2>'.$marker.'</h2><p>'.str_repeat('Nội dung viết lại đầy đủ cho kiểm thử quyền sở hữu. ', 8).'</p>';
    }
}
