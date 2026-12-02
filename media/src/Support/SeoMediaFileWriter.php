<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Media\Support;

use App\Support\RuntimeLogger;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Shared write contract cho file ảnh local trên disk `public`.
 *
 * Disk public cấu hình `throw=false` → Storage::put() lỗi chỉ trả false. Mọi luồng tạo/ghi đè
 * ảnh phải đi qua đây để không bao giờ trả success / tạo SeoMedia khi file chưa nằm trên disk.
 *
 * - writeNew(): temp cùng thư mục → put() !== false → đọc lại (size + sha1 + magic bytes)
 *   → rename vào path cuối (không ghi đè file đang có) → luôn dọn temp.
 * - replaceAtomically(): cho overwrite (watermark): encode ra temp cùng thư mục → verify
 *   → rename() thay thế atomic; lỗi → file gốc giữ nguyên.
 */
final class SeoMediaFileWriter
{
    public const LOG_WRITE_FAILED = 'seo_media.file_write_failed';

    public const LOG_REPLACE_FAILED = 'seo_media.file_replace_failed';

    public function __construct(
        private readonly string $diskName = 'public',
        private readonly SeoConvertedImageValidator $validator = new SeoConvertedImageValidator,
    ) {}

    /**
     * @param  array<string, mixed>  $logContext
     *
     * @throws RuntimeException khi file không được persist hợp lệ (đã dọn temp/file dở).
     */
    public function writeNew(string $relativePath, string $binary, array $logContext = []): void
    {
        $relativePath = self::normalize($relativePath);
        $disk = $this->disk();
        $context = ['path' => $relativePath, 'bytes' => strlen($binary)] + $logContext;

        if ($relativePath === '') {
            $this->fail(self::LOG_WRITE_FAILED, 'empty_path', $context);
        }
        if ($binary === '') {
            $this->fail(self::LOG_WRITE_FAILED, 'empty_binary', $context);
        }
        if ($this->validator->detectImageExtensionFromBytes($binary) === null) {
            $this->fail(self::LOG_WRITE_FAILED, 'binary_not_image', $context);
        }

        $dir = trim(dirname($relativePath), './');
        $tempRelative = ($dir !== '' ? $dir.'/' : '').'.tmp-'.Str::lower(Str::random(12)).'-'.basename($relativePath);

        try {
            if ($dir !== '' && ! $disk->exists($dir)) {
                $disk->makeDirectory($dir);
            }

            if ($disk->put($tempRelative, $binary) === false) {
                $this->fail(self::LOG_WRITE_FAILED, 'put_returned_false', $context + $this->diskDiagnostics($dir));
            }

            $tempAbsolute = $disk->path($tempRelative);
            $this->assertPersisted($tempAbsolute, $binary, $context);

            if ($disk->exists($relativePath)) {
                // Allocator vừa thấy path trống → có request khác ghi trước. Không ghi đè.
                $this->fail(self::LOG_WRITE_FAILED, 'path_collision', $context);
            }

            $finalAbsolute = $disk->path($relativePath);
            if (! @rename($tempAbsolute, $finalAbsolute)) {
                $this->fail(self::LOG_WRITE_FAILED, 'rename_failed', $context + $this->diskDiagnostics($dir));
            }

            $this->assertPersisted($finalAbsolute, $binary, $context);
        } catch (Throwable $e) {
            if (! $e instanceof RuntimeException || ! str_starts_with($e->getMessage(), 'Không lưu được file ảnh')) {
                RuntimeLogger::warning(self::LOG_WRITE_FAILED, $context + [
                    'reason' => 'exception',
                    'message' => $e->getMessage(),
                ]);
                throw new RuntimeException('Không lưu được file ảnh (exception).', 0, $e);
            }

            throw $e;
        } finally {
            if ($disk->exists($tempRelative)) {
                $disk->delete($tempRelative);
            }
        }
    }

    /**
     * Ghi đè an toàn: $encode(string $tempAbsolutePath) phải ghi ảnh mới vào temp (cùng
     * extension với file gốc). Verify xong mới rename() đè lên file gốc.
     *
     * @param  callable(string): void  $encode
     * @param  array<string, mixed>  $logContext
     *
     * @throws RuntimeException khi encode/verify/rename lỗi — file gốc giữ nguyên.
     */
    public function replaceAtomically(string $absolutePath, callable $encode, array $logContext = []): void
    {
        $context = ['absolute_path' => $absolutePath] + $logContext;
        $dir = dirname($absolutePath);
        $tempAbsolute = $dir.DIRECTORY_SEPARATOR.'.tmp-'.Str::lower(Str::random(12)).'-'.basename($absolutePath);

        try {
            $encode($tempAbsolute);

            clearstatcache(true, $tempAbsolute);
            $size = is_file($tempAbsolute) ? (int) filesize($tempAbsolute) : 0;
            if ($size <= 0) {
                $this->fail(self::LOG_REPLACE_FAILED, 'temp_empty', $context);
            }
            $info = @getimagesize($tempAbsolute);
            if (! is_array($info) || (int) ($info[0] ?? 0) <= 0 || (int) ($info[1] ?? 0) <= 0) {
                $this->fail(self::LOG_REPLACE_FAILED, 'temp_not_decodable', $context + ['bytes' => $size]);
            }

            if (! @rename($tempAbsolute, $absolutePath)) {
                $this->fail(self::LOG_REPLACE_FAILED, 'rename_failed', $context + ['bytes' => $size]);
            }
        } catch (Throwable $e) {
            if (! $e instanceof RuntimeException || ! str_starts_with($e->getMessage(), 'Không lưu được file ảnh')) {
                RuntimeLogger::warning(self::LOG_REPLACE_FAILED, $context + [
                    'reason' => 'exception',
                    'message' => $e->getMessage(),
                ]);
                throw new RuntimeException('Không lưu được file ảnh (exception).', 0, $e);
            }

            throw $e;
        } finally {
            if (is_file($tempAbsolute)) {
                @unlink($tempAbsolute);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function assertPersisted(string $absolutePath, string $binary, array $context): void
    {
        clearstatcache(true, $absolutePath);
        if (! is_file($absolutePath)) {
            $this->fail(self::LOG_WRITE_FAILED, 'file_missing_after_write', $context);
        }

        $size = (int) filesize($absolutePath);
        if ($size !== strlen($binary)) {
            $this->fail(self::LOG_WRITE_FAILED, 'size_mismatch', $context + ['written_bytes' => $size]);
        }

        if (sha1_file($absolutePath) !== sha1($binary)) {
            $this->fail(self::LOG_WRITE_FAILED, 'checksum_mismatch', $context);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function fail(string $event, string $reason, array $context): never
    {
        RuntimeLogger::warning($event, $context + ['reason' => $reason]);

        throw new RuntimeException('Không lưu được file ảnh ('.$reason.').');
    }

    /**
     * @return array<string, mixed>
     */
    private function diskDiagnostics(string $dir): array
    {
        try {
            $absoluteDir = $this->disk()->path($dir);

            return [
                'dir_exists' => is_dir($absoluteDir),
                'dir_writable' => is_writable($absoluteDir),
                'free_bytes' => @disk_free_space(is_dir($absoluteDir) ? $absoluteDir : dirname($absoluteDir)) ?: null,
            ];
        } catch (Throwable) {
            return [];
        }
    }

    private function disk(): Filesystem
    {
        return Storage::disk($this->diskName);
    }

    private static function normalize(string $path): string
    {
        return ltrim(str_replace('\\', '/', trim($path)), '/');
    }
}
