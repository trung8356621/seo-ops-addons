<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Media\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Omnichannel\Addons\Media\Models\SeoImageOptimizationSetting;
use Omnichannel\Addons\Media\Models\SeoMedia;
use Omnichannel\Addons\Media\Services\SeoImageOptimizationService;
use Omnichannel\Addons\Media\Services\SeoMediaPathAllocator;
use Omnichannel\Addons\Media\Services\SeoMediaStorageService;
use Omnichannel\Addons\Media\Support\SeoMediaFileWriter;
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;

/**
 * Storage write contract (incident audit 2026-12-02, D1): disk `public` có throw=false nên
 * Storage::put() lỗi chỉ trả false. Không được tạo SeoMedia / trả URL khi file chưa nằm trên
 * disk hợp lệ; lỗi sau khi ghi → gỡ record + file (không orphan).
 */
final class SeoMediaStorageWriteContractTest extends TestCase
{
    private const C = 'omi_seo_ai';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->createSchema();
        $this->resetSeoMediaMetaCache();
    }

    protected function tearDown(): void
    {
        Schema::connection(self::C)->dropIfExists('seo_media_meta');
        Schema::connection(self::C)->dropIfExists('seo_media');
        $this->resetSeoMediaMetaCache();
        Mockery::close();
        parent::tearDown();
    }

    public function test_clipboard_upload_persists_valid_file_then_record(): void
    {
        $media = $this->service($this->png())->storeUpload(UploadedFile::fake()->image('image.png'), null, null, 'clipboard');

        self::assertTrue(Storage::disk('public')->exists((string) $media->path));
        self::assertSame($this->png(), Storage::disk('public')->get((string) $media->path));
        self::assertSame('/storage/'.$media->path, $media->publicUrl());
        self::assertSame(1, SeoMedia::query()->count());
        self::assertSame([], $this->tempFiles(), 'no temp file left behind');
    }

    public function test_import_url_persists_valid_file_then_record(): void
    {
        Http::fake(['*' => Http::response($this->png(), 200, ['Content-Type' => 'image/png'])]);

        $media = $this->service($this->png())->storeFromRemoteUrl('https://images.example.test/a.png', null, null, true);

        self::assertSame('url_import', (string) $media->source);
        self::assertSame($this->png(), Storage::disk('public')->get((string) $media->path));
        self::assertSame(1, SeoMedia::query()->count());
    }

    public function test_put_returning_false_creates_no_record_and_throws(): void
    {
        $real = Storage::disk('public');
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('exists')->andReturnFalse();
        $disk->shouldReceive('makeDirectory')->andReturnTrue();
        $disk->shouldReceive('put')->andReturnFalse();
        $disk->shouldReceive('path')->andReturnUsing(static fn (string $p): string => $real->path($p));
        $disk->shouldReceive('delete')->andReturnTrue();
        Storage::set('public', $disk);

        try {
            $this->service($this->png())->storeUpload(UploadedFile::fake()->image('image.png'), null, null, 'clipboard');
            self::fail('storeUpload must throw when the filesystem write fails');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('put_returned_false', $e->getMessage());
        }

        self::assertSame(0, SeoMedia::query()->count(), 'no orphan media record');
    }

    public function test_non_image_binary_is_never_persisted(): void
    {
        $this->expectException(RuntimeException::class);

        try {
            $this->service('not an image at all')->storeUpload(UploadedFile::fake()->image('image.png'), null, null, 'clipboard');
        } finally {
            self::assertSame(0, SeoMedia::query()->count());
            self::assertSame([], Storage::disk('public')->allFiles('uploads/seo_media'));
        }
    }

    public function test_record_creation_failure_removes_written_file(): void
    {
        Schema::connection(self::C)->dropIfExists('seo_media');

        try {
            $this->service($this->png())->storeUpload(UploadedFile::fake()->image('image.png'), null, null, 'clipboard');
            self::fail('must throw when the media record cannot be created');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Không lưu được ảnh', $e->getMessage());
        }

        self::assertSame([], Storage::disk('public')->allFiles('uploads/seo_media'), 'no orphan file');
    }

    public function test_write_new_refuses_to_overwrite_existing_file(): void
    {
        Storage::disk('public')->put('uploads/seo_media/taken.png', 'original');

        try {
            (new SeoMediaFileWriter)->writeNew('uploads/seo_media/taken.png', $this->png());
            self::fail('must not overwrite an existing file');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('path_collision', $e->getMessage());
        }

        self::assertSame('original', Storage::disk('public')->get('uploads/seo_media/taken.png'));
        self::assertSame([], $this->tempFiles());
    }

    public function test_replace_atomically_keeps_original_when_encode_fails(): void
    {
        Storage::disk('public')->put('uploads/seo_media/wm.png', $this->png());
        $absolute = Storage::disk('public')->path('uploads/seo_media/wm.png');

        try {
            (new SeoMediaFileWriter)->replaceAtomically($absolute, static function (string $temp): void {
                file_put_contents($temp, 'half-written');
            });
            self::fail('invalid encode output must be rejected');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('temp_not_decodable', $e->getMessage());
        }

        self::assertSame($this->png(), Storage::disk('public')->get('uploads/seo_media/wm.png'));
        self::assertSame([], $this->tempFiles());
    }

    private function service(string $binary): SeoMediaStorageService
    {
        $optimization = Mockery::mock(SeoImageOptimizationService::class);
        $optimization->shouldReceive('resolveForSite')->andReturn(new SeoImageOptimizationSetting);
        $processed = function () use ($binary): array {
            $allocated = (new SeoMediaPathAllocator)->allocate('paste-'.bin2hex(random_bytes(8)), 'png');

            return $allocated + ['alt_text' => 'alt', 'binary' => $binary];
        };
        $optimization->shouldReceive('processUpload')->andReturnUsing($processed);
        $optimization->shouldReceive('processBinary')->andReturnUsing($processed);

        return new SeoMediaStorageService($optimization, new SeoMediaPathAllocator);
    }

    /**
     * @return list<string>
     */
    private function tempFiles(): array
    {
        return array_values(array_filter(
            Storage::disk('public')->allFiles('uploads/seo_media'),
            static fn (string $p): bool => str_contains(basename($p), '.tmp-'),
        ));
    }

    private function png(): string
    {
        return (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        );
    }

    private function resetSeoMediaMetaCache(): void
    {
        (new ReflectionClass(SeoMedia::class))->getProperty('hasMetaTable')->setValue(null, null);
    }

    private function createSchema(): void
    {
        $schema = Schema::connection(self::C);
        $schema->dropIfExists('seo_media_meta');
        $schema->dropIfExists('seo_media');
        $schema->create('seo_media', function (Blueprint $t): void {
            $t->id();
            $t->string('filename')->nullable();
            $t->string('slug')->nullable();
            $t->string('path')->nullable();
            $t->string('url')->nullable();
            $t->string('source')->nullable();
            $t->string('ai_generator')->nullable();
            $t->text('alt_text')->nullable();
            $t->string('status')->nullable();
            $t->text('error_message')->nullable();
            $t->timestamps();
        });
        $schema->create('seo_media_meta', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('media_id');
            $t->string('meta_key');
            $t->longText('meta_value')->nullable();
            $t->timestamps();
            $t->unique(['media_id', 'meta_key']);
        });
    }
}
