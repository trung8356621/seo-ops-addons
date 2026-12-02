<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Media\Services;

use App\Support\RuntimeLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Bằng chứng "file local còn được dùng" trước khi bất kỳ cleanup nào xóa media.
 *
 * Fail-closed: không chứng minh được là không còn tham chiếu → coi là đang được dùng.
 * So khớp theo basename (paste-….png, import-….jpg, slug-1.png) để bắt được cả URL tương đối,
 * URL tuyệt đối và JSON editor_document có escape "\/". Trùng basename lỏng chỉ làm giữ file
 * thừa (an toàn), không bao giờ làm xóa nhầm.
 *
 * Nguồn tham chiếu (mọi article, kể cả soft-deleted vì có thể khôi phục):
 * - articles.body / editor_document / excerpt / blocks
 * - article_meta.meta_value (featured/gallery/product gallery URL list…)
 * - article_media_states.display_url (featured projection)
 */
final class SeoMediaReferenceGuard
{
    private const CONNECTION = 'omi_seo_ai';

    private const CHUNK = 25;

    /**
     * @param  list<string>  $pathsOrUrls  relative path (uploads/seo_media/x.png) hoặc URL /storage/…
     * @return array<string, true> key = input gốc còn được tham chiếu (hoặc không kiểm chứng được)
     */
    public function referenced(array $pathsOrUrls): array
    {
        $byBasename = [];
        $out = [];
        foreach ($pathsOrUrls as $input) {
            $input = (string) $input;
            $basename = self::basename($input);
            if ($basename === '') {
                // Không xác định được file → không thể chứng minh an toàn.
                $out[$input] = true;

                continue;
            }
            $byBasename[$basename][] = $input;
        }

        if ($byBasename === []) {
            return $out;
        }

        $sources = [
            ['articles', ['body', 'editor_document', 'excerpt', 'blocks']],
            ['article_meta', ['meta_value']],
            ['article_media_states', ['display_url']],
        ];

        $foundBasenames = [];
        foreach (array_chunk(array_keys($byBasename), self::CHUNK) as $chunk) {
            foreach ($sources as [$table, $columns]) {
                try {
                    $schema = Schema::connection(self::CONNECTION);
                    if (! $schema->hasTable($table)) {
                        // Bảng không tồn tại = không có dữ liệu nào tham chiếu được.
                        continue;
                    }
                    $columns = array_values(array_filter(
                        $columns,
                        static fn (string $c): bool => $schema->hasColumn($table, $c),
                    ));
                    if ($columns === []) {
                        continue;
                    }

                    foreach ($this->matchedBasenames($table, $columns, $chunk) as $hit) {
                        $foundBasenames[$hit] = true;
                    }
                } catch (Throwable $e) {
                    RuntimeLogger::warning('seo_media.reference_guard.check_failed', [
                        'table' => $table,
                        'basenames' => $chunk,
                        'message' => $e->getMessage(),
                    ]);
                    foreach ($chunk as $basename) {
                        $foundBasenames[$basename] = true;
                    }
                }
            }
        }

        foreach ($foundBasenames as $basename => $_) {
            foreach ($byBasename[$basename] ?? [] as $input) {
                $out[$input] = true;
            }
        }

        return $out;
    }

    public function isReferenced(string $pathOrUrl): bool
    {
        return isset($this->referenced([$pathOrUrl])[$pathOrUrl]);
    }

    public static function basename(string $pathOrUrl): string
    {
        $path = trim($pathOrUrl);
        if ($path === '') {
            return '';
        }

        $parsed = parse_url($path, PHP_URL_PATH);
        if (is_string($parsed) && $parsed !== '') {
            $path = $parsed;
        }

        $basename = basename(str_replace('\\', '/', rawurldecode($path)));

        return $basename === '.' || $basename === '/' ? '' : $basename;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $basenames
     * @return list<string>
     */
    private function matchedBasenames(string $table, array $columns, array $basenames): array
    {
        $query = DB::connection(self::CONNECTION)->table($table)->select($columns);
        $query->where(function ($q) use ($columns, $basenames): void {
            foreach ($columns as $column) {
                foreach ($basenames as $basename) {
                    // Không escape: `_`/`%` khớp rộng hơn (superset), str_contains bên dưới xác nhận lại.
                    $q->orWhere($column, 'like', '%'.$basename.'%');
                }
            }
        });

        $hits = [];
        foreach ($query->cursor() as $row) {
            $haystack = '';
            foreach ($columns as $column) {
                $haystack .= "\n".(string) ($row->{$column} ?? '');
            }
            $haystack = str_replace('\\/', '/', $haystack);
            foreach ($basenames as $basename) {
                if (! isset($hits[$basename]) && str_contains($haystack, $basename)) {
                    $hits[$basename] = true;
                }
            }
            if (count($hits) === count($basenames)) {
                break;
            }
        }

        return array_keys($hits);
    }
}
