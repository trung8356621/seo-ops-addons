<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ExternalAgent;

use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\PlanItemContentType;
use Omnichannel\Addons\Media\Models\SeoMedia;
use Omnichannel\Addons\Media\Services\ArticleMediaLocalService;
use Omnichannel\Addons\Media\Services\SeoMediaPathAllocator;
use Omnichannel\Addons\Media\Services\SeoMediaStorageService;
use Omnichannel\Addons\Media\Support\NativeAgentImage;
use Omnichannel\Addons\Media\Support\SeoMediaFileWriter;
use Omnichannel\Addons\Seo\Support\ArticleHtmlStructure;
use RuntimeException;

/**
 * Images of an article (not of a product, see NativeProductImageService): a thumbnail and up to three pictures in the
 * sections they explain. The Agent plans them on the Manager's computer and makes them there; SEO-OPS keeps the plan,
 * puts each picture into its section and takes it out again when the Manager does not want it.
 *
 * Slots: `thumbnail` (featured image, never in the text) and `s1`–`s3`. A section is found by its heading, so the text
 * may change in between. Pictures of people are never moved, replaced or removed.
 */
final class NativeArticleImageService
{
    public const META = 'native_article_images';

    public const THUMBNAIL = 'thumbnail';

    private const SLOTS = [self::THUMBNAIL, 's1', 's2', 's3'];

    public function __construct(
        private readonly ArticleMediaLocalService $media,
    ) {}

    /** @return array<string, mixed> what is needed to plan the images, and the plan when there is one */
    public function read(SeoProjectTask $task): array
    {
        $article = $this->article($task);
        $html = (string) $article->body;
        $sections = ArticleHtmlStructure::sections($html);
        $state = $this->state($article);

        return [
            'task_id' => (int) $task->id, 'article_id' => (int) $article->id, 'title' => (string) $article->title,
            'keyword' => (string) $task->keyword, 'domain' => (string) Site::query()->whereKey((int) $article->site_id)->value('domain'),
            'editable' => (string) ($article->review_status ?? '') !== 'approved' && trim($html) !== '',
            'max_sections' => $this->room($sections),
            'thumbnail_open' => $this->thumbnailOpen($article, $state),
            'sections' => array_map(static fn (array $s): array => [
                'id' => ArticleHtmlStructure::sectionId($sections, $s['index']), 'heading' => $s['heading'], 'kind' => $s['kind'],
                'eligible' => self::eligible($s), 'has_image' => $s['has_image'], 'text' => self::digest($s['html']),
            ], $sections),
            'recent_concepts' => $this->recentConcepts($article),
        ] + $this->view($article);
    }

    /**
     * Keeps the plan. Images that are in the article stay with their part of the plan; only open parts are planned again.
     *
     * @param  array<string, mixed>  $input  concept {scene, person, object, tone, title_style}, images [{slot, section, prompt, alt}]
     * @return array<string, mixed>
     */
    public function plan(SeoProjectTask $task, array $input): array
    {
        $article = $this->editable($task);

        return NativeArticleAuditService::locked($article, function () use ($article, $input): array {
            $state = $this->state($article);
            $sections = ArticleHtmlStructure::sections((string) $article->body);
            $byId = [];
            foreach ($sections as $s) {
                $byId[ArticleHtmlStructure::sectionId($sections, $s['index'])] = $s;
            }
            $kept = array_filter((array) ($state['items'] ?? []), static fn (array $i): bool => $i['state'] === 'placed');
            $items = $kept;
            $used = array_column($kept, 'section');
            foreach (array_values((array) ($input['images'] ?? [])) as $row) {
                $slot = is_array($row) ? (string) ($row['slot'] ?? '') : '';
                if (! in_array($slot, self::SLOTS, true) || isset($items[$slot])) {
                    throw new InvalidArgumentException('Kế hoạch ảnh có vị trí không hợp lệ hoặc đã có ảnh.');
                }
                $prompt = trim((string) ($row['prompt'] ?? ''));
                $alt = self::line($row['alt'] ?? '', 200);
                if (mb_strlen($prompt) < 80 || mb_strlen($prompt) > 6000 || $alt === '') {
                    throw new InvalidArgumentException("Ảnh {$slot} thiếu mô tả hoặc ALT.");
                }
                $item = ['slot' => $slot, 'section' => null, 'heading' => null, 'prompt' => $prompt, 'alt' => $alt, 'state' => 'planned'];
                if ($slot === self::THUMBNAIL) {
                    if (! $this->thumbnailOpen($article, $state)) {
                        throw new RuntimeException('THUMBNAIL_EXISTS: bài đã có ảnh đại diện, không thay ảnh của người khác.', 409);
                    }
                } else {
                    $id = (string) ($row['section'] ?? '');
                    if (! isset($byId[$id]) || in_array($id, $used, true) || ! self::eligible($byId[$id])) {
                        throw new InvalidArgumentException("Ảnh {$slot} chọn phần không nhận ảnh.");
                    }
                    $used[] = $id;
                    $item = ['section' => $id, 'heading' => $byId[$id]['heading']] + $item;
                }
                $items[$slot] = $item;
            }
            if (count($items) - count($kept) - (isset($items[self::THUMBNAIL]) && ! isset($kept[self::THUMBNAIL]) ? 1 : 0) > $this->room($sections)) {
                throw new InvalidArgumentException('Bài chỉ có tối đa 3 ảnh trong thân bài.');
            }
            if ($items === []) {
                throw new InvalidArgumentException('Kế hoạch chưa có ảnh nào.');
            }
            $concept = [];
            foreach (['scene', 'person', 'object', 'tone', 'title_style'] as $key) {
                $concept[$key] = self::line(((array) ($input['concept'] ?? []))[$key] ?? '', 300);
            }
            // Pictures that stay were made for the concept that is there.
            $this->save($article, ['concept' => $kept !== [] && ! empty($state['concept']) ? $state['concept'] : $concept, 'items' => $items, 'at' => now()->toIso8601String()]);

            return $this->view($article);
        });
    }

    /**
     * Keeps one picture and puts it into the article. The same request_id again changes nothing; another one replaces
     * the picture this slot had.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function submit(SeoProjectTask $task, array $input, ?int $userId): array
    {
        $requestId = trim((string) ($input['request_id'] ?? ''));
        if (preg_match('/^[A-Za-z0-9._:-]{8,120}$/', $requestId) !== 1) {
            throw new InvalidArgumentException('request_id is required (8–120 chars, letters/digits/._:-).');
        }
        [$binary, $extension] = NativeProductImageService::decode((string) ($input['image_base64'] ?? ''));
        $article = $this->editable($task);

        return NativeArticleAuditService::locked($article, function () use ($task, $article, $input, $requestId, $binary, $extension, $userId): array {
            [$state, $slot, $item] = $this->item($article, $input);
            if (($item['request_id'] ?? null) === $requestId) {
                return ['replayed' => true] + $this->view($article);
            }
            $old = isset($item['media_id']) ? SeoMedia::query()->find((int) $item['media_id']) : null;
            $mark = array_filter([
                'kind' => 'article_'.$slot, 'request_id' => $requestId, 'task_id' => (int) $task->id, 'actor_id' => $userId,
                'provider' => self::line($input['provider'] ?? '', 80), 'model' => self::line($input['model'] ?? '', 120),
            ], static fn ($v): bool => $v !== null && $v !== '');
            app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->ensureCurrent($article, 'native_agent.image');
            $image = $this->store($article, $item, $binary, $extension, $mark);
            try {
                $article->getConnection()->transaction(function () use ($article, $state, $slot, $item, $image, $old, $input, $requestId, $userId): void {
                    $fresh = SeoArticle::query()->whereKey($article->id)->lockForUpdate()->firstOrFail();
                    if ($slot === self::THUMBNAIL) {
                        if ($old === null && ! $this->thumbnailOpen($fresh, $state)) {
                            throw new RuntimeException('THUMBNAIL_EXISTS: bài đã có ảnh đại diện, không thay ảnh của người khác.', 409);
                        }
                        $this->media->applyFeaturedLocal($fresh, (int) $image->id, $image->publicUrl());
                    } else {
                        NativeArticleAuditService::saveBody($fresh, $this->place($fresh, $item, $image, $old), $userId, 'native_agent.image');
                    }
                    $this->media->linkSeoMediaToArticle($image, $fresh);
                    $note = self::line($input['check'] ?? '', 500);
                    $state['items'][$slot] = array_filter([
                        'state' => 'placed', 'media_id' => (int) $image->id, 'request_id' => $requestId, 'provider' => self::line($input['provider'] ?? '', 80) ?: null,
                        'check_ok' => is_bool($input['check_ok'] ?? null) ? $input['check_ok'] : null, 'check' => $note !== '' ? $note : null, 'accepted_at' => null,
                    ], static fn ($v): bool => $v !== null) + array_diff_key($item, array_flip(['check', 'check_ok', 'accepted_at', 'comment']));
                    $this->save($fresh, $state);
                });
            } catch (\Throwable $e) {
                $path = (string) $image->path;
                $image->delete();
                Storage::disk('public')->delete($path);
                throw $e;
            }
            app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->record($article, \Omnichannel\Addons\Content\Models\SeoArticleRelease::AI_IMAGE, $userId, [
                'channel' => 'native', 'request_id' => $requestId, 'slot' => $slot, 'media_id' => (int) $image->id,
            ] + \Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::origin($input));

            return ['replayed' => false] + $this->view($article);
        });
    }

    /**
     * The Manager's answer to one picture: accept, drop (out of the article, the file stays in the library), or redo
     * with a remark that the next picture has to follow.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function decide(SeoProjectTask $task, array $input, ?int $userId): array
    {
        $article = $this->editable($task);

        return NativeArticleAuditService::locked($article, function () use ($article, $input, $userId): array {
            [$state, $slot, $item] = $this->item($article, $input);
            $decision = (string) ($input['decision'] ?? '');
            $placed = ($item['state'] ?? '') === 'placed';
            if ($decision === 'accept' && $placed) {
                $item['accepted_at'] = now()->toIso8601String();
            } elseif ($decision === 'redo') {
                $item['comment'] = self::line($input['comment'] ?? '', 600);
                unset($item['accepted_at']);
            } elseif ($decision === 'drop') {
                $image = isset($item['media_id']) ? SeoMedia::query()->find((int) $item['media_id']) : null;
                if ($placed && $image instanceof SeoMedia) {
                    app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->ensureCurrent($article, 'native_agent.image');
                    $this->remove($article, $slot, $image, $userId);
                    app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->record($article, \Omnichannel\Addons\Content\Models\SeoArticleRelease::STAFF_EDIT, $userId, ['channel' => 'native', 'dropped_image' => $slot]);
                }
                $item = ['state' => 'dropped'] + array_diff_key($item, array_flip(['media_id', 'request_id', 'accepted_at', 'check', 'check_ok', 'comment']));
            } else {
                throw new InvalidArgumentException('decision must be accept, drop or redo, and only a picture that is there can be accepted.');
            }
            $state['items'][$slot] = $item;
            $this->save($article, $state);

            return $this->view($article);
        });
    }

    /** A small copy of one picture for the Manager's screen. @param  array<string, mixed>  $input @return array{slot: string, mime: string, base64: string} */
    public function preview(SeoProjectTask $task, array $input): array
    {
        [, $slot, $item] = $this->item($this->article($task), $input);
        $path = (string) SeoMedia::query()->find((int) ($item['media_id'] ?? 0))?->path;
        $image = $path !== '' && Storage::disk('public')->exists($path) ? @imagecreatefromstring((string) Storage::disk('public')->get($path)) : false;
        if ($image === false) {
            throw new RuntimeException('IMAGE_MISSING: chưa có ảnh ở vị trí này.', 404);
        }
        $small = imagesx($image) > 960 ? imagescale($image, 960) : $image;
        ob_start();
        imagejpeg($small, null, 82);

        return ['slot' => $slot, 'mime' => 'image/jpeg', 'base64' => base64_encode((string) ob_get_clean())];
    }

    /**
     * For the list of a month (one query): how far the images of an article are.
     *
     * @param  list<int>  $articleIds
     * @return array<int, array{state: string, placed: int, total: int, open: int}>
     */
    public function states(array $articleIds): array
    {
        $rows = $articleIds === [] ? collect() : DB::connection('omi_seo_ai')->table('article_meta')->whereIn('article_id', $articleIds)->where('meta_key', self::META)->pluck('meta_value', 'article_id');

        return $rows->map(static fn ($json): array => self::summary((array) ((json_decode((string) $json, true) ?: [])['items'] ?? [])))->all();
    }

    /** @param  array<string, array<string, mixed>>  $items */
    private static function summary(array $items): array
    {
        $items = array_filter($items, static fn (array $i): bool => $i['state'] !== 'dropped');
        $placed = array_filter($items, static fn (array $i): bool => $i['state'] === 'placed');
        $open = array_filter($placed, static fn (array $i): bool => empty($i['accepted_at']));

        return [
            'state' => match (true) {
                $items === [] => 'none',
                count($placed) < count($items) => 'planned',
                $open !== [] => 'review',
                default => 'done',
            },
            'placed' => count($placed), 'total' => count($items), 'open' => count($open),
        ];
    }

    /** @param  array<string, mixed>  $item */
    private function place(SeoArticle $article, array $item, SeoMedia $image, ?SeoMedia $old): string
    {
        $html = (string) $article->body;
        $figure = '<figure class="wp-block-image aligncenter"><img src="'.htmlspecialchars($image->publicUrl(), ENT_QUOTES).'" alt="'.htmlspecialchars((string) $item['alt'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'" /></figure>';
        if ($old instanceof SeoMedia) {
            $html = NativeAgentImage::removeImage($html, $old->publicUrl());
        }
        $sections = ArticleHtmlStructure::sections($html);
        foreach ($sections as $s) {
            if (ArticleHtmlStructure::sectionId($sections, $s['index']) !== $item['section']) {
                continue;
            }
            if ($s['has_image']) {
                throw new RuntimeException('SECTION_HAS_IMAGE: phần này đã có ảnh khác, không chèn thêm.', 409);
            }

            return substr_replace($html, ArticleHtmlStructure::insertAfterFirstParagraph($s['html'], $figure), $s['start'], $s['length']);
        }

        throw new RuntimeException('SECTION_GONE: tiêu đề của phần này đã đổi hoặc bị xóa. Lập lại kế hoạch ảnh.', 409);
    }

    private function remove(SeoArticle $article, string $slot, SeoMedia $image, ?int $userId): void
    {
        if ($slot !== self::THUMBNAIL) {
            $html = NativeAgentImage::removeImage((string) $article->body, $image->publicUrl());
            if ($html !== (string) $article->body) {
                NativeArticleAuditService::saveBody($article, $html, $userId, 'native_agent.image');
            }
        } elseif ($this->featuredId($article) === (int) $image->id) {
            $this->media->clearFeaturedLocal($article);
            // The website never had this picture, so there is nothing to clear there.
            $article->articleMetas()->where('meta_key', ArticleMediaLocalService::META_FEATURED_CLEAR_PENDING)->delete();
            $article->unsetRelation('articleMetas');
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $mark
     */
    private function store(SeoArticle $article, array $item, string $binary, string $extension, array $mark): SeoMedia
    {
        $name = Str::slug(mb_substr((string) ($item['heading'] ?? $article->title), 0, 80)) ?: 'anh-bai-viet';
        $path = app(SeoMediaPathAllocator::class)->allocate($name.'-minh-hoa', $extension);
        app(SeoMediaFileWriter::class)->writeNew($path['relative_path'], $binary, ['article_id' => (int) $article->id, 'source' => NativeAgentImage::SOURCE]);
        try {
            return SeoMedia::query()->create([
                'site_id' => (int) $article->site_id, 'article_id' => [(int) $article->id],
                'filename' => $path['filename'], 'slug' => $path['slug'], 'path' => $path['relative_path'],
                'url' => app(SeoMediaStorageService::class)->urlForPath($path['relative_path']),
                'source' => NativeAgentImage::SOURCE, 'status' => 'completed', 'alt_text' => (string) $item['alt'],
                'ai_generator' => trim(($mark['provider'] ?? '').' '.($mark['model'] ?? '')) ?: NativeAgentImage::SOURCE,
                'prompt_variables' => [NativeAgentImage::KEY => $mark],
            ]);
        } catch (\Throwable $e) {
            Storage::disk('public')->delete($path['relative_path']);
            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: array<string, mixed>, 1: string, 2: array<string, mixed>}
     */
    private function item(SeoArticle $article, array $input): array
    {
        $state = $this->state($article);
        $slot = (string) ($input['slot'] ?? '');
        if (! isset($state['items'][$slot])) {
            throw new RuntimeException('IMAGE_NOT_PLANNED: ảnh này không có trong kế hoạch ảnh của bài.', 409);
        }

        return [$state, $slot, $state['items'][$slot]];
    }

    /** @param  array<string, mixed>  $section */
    private static function eligible(array $section): bool
    {
        return ArticleHtmlStructure::wantsImage($section) && ! $section['has_image'];
    }

    /**
     * How many more pictures the text takes: three in all, those of people included.
     *
     * @param  list<array<string, mixed>>  $sections
     */
    private function room(array $sections): int
    {
        $there = count(array_filter($sections, static fn (array $s): bool => $s['has_image']));

        return max(0, min(ArticleHtmlStructure::MAX_RECOMMENDED_IMAGES - $there, count(array_filter($sections, self::eligible(...)))));
    }

    /** @param  array<string, mixed>  $state */
    private function thumbnailOpen(SeoArticle $article, array $state): bool
    {
        $url = trim((string) $article->articleMetas()->where('meta_key', ArticleMediaLocalService::META_FEATURED_URL)->value('meta_value'));

        return $url === '' || ($this->featuredId($article) > 0 && $this->featuredId($article) === (int) ($state['items'][self::THUMBNAIL]['media_id'] ?? 0));
    }

    private function featuredId(SeoArticle $article): int
    {
        return (int) $article->articleMetas()->where('meta_key', ArticleMediaLocalService::META_FEATURED_ATTACHMENT_ID)->value('meta_value');
    }

    /** A section with several sub-headings is told by them and their first sentences, a short one by its text. */
    private static function digest(string $html): string
    {
        preg_match_all('/<h3\b[^>]*>([\s\S]*?)<\/h3\s*>((?:(?!<h3\b)[\s\S])*)/iu', $html, $m, PREG_SET_ORDER);
        if (count($m) >= 2) {
            return implode("\n", array_map(static fn (array $h): string => '- '.ArticleHtmlStructure::plainText($h[1]).': '.mb_substr(ArticleHtmlStructure::plainText($h[2]), 0, 220), $m));
        }

        return mb_substr(ArticleHtmlStructure::plainText(preg_replace('/<h2\b[^>]*>[\s\S]*?<\/h2\s*>/iu', '', $html) ?? $html), 0, 1500);
    }

    /** @return list<array<string, string>> concepts of the last articles of the website, so a new one can differ */
    private function recentConcepts(SeoArticle $article): array
    {
        return DB::connection('omi_seo_ai')->table('article_meta as m')->join('articles as a', 'a.id', '=', 'm.article_id')
            ->where('m.meta_key', self::META)->where('a.site_id', (int) $article->site_id)->where('a.id', '!=', (int) $article->id)
            ->orderByDesc('m.id')->limit(5)->pluck('m.meta_value')
            ->map(static fn ($json): array => array_filter((array) ((json_decode((string) $json, true) ?: [])['concept'] ?? [])))->filter()->values()->all();
    }

    private function editable(SeoProjectTask $task): SeoArticle
    {
        $article = $this->article($task);
        if ((string) ($article->review_status ?? '') === 'approved') {
            throw new RuntimeException('ARTICLE_APPROVED: bài đã được duyệt, ảnh chỉ sửa trên Web.', 409);
        }
        if (trim((string) $article->body) === '') {
            throw new RuntimeException('ARTICLE_EMPTY: nội dung bài chưa có trong SEO-OPS.', 409);
        }

        return $article;
    }

    private function article(SeoProjectTask $task): SeoArticle
    {
        if (app(PlanItemContentType::class)->forTask($task)['content_type'] === PlanItemContentType::PRODUCT) {
            throw new RuntimeException('IMAGES_ONLY_FOR_ARTICLES: trang sản phẩm dùng bộ ảnh sản phẩm.', 409);
        }
        $article = $task->article_id ? SeoArticle::query()->with('articleMetas')->find((int) $task->article_id) : null;
        if (! $article instanceof SeoArticle) {
            throw new RuntimeException('ARTICLE_REQUIRED: bài chưa được viết nên chưa tạo ảnh.', 409);
        }

        return $article;
    }

    /** @return array<string, mixed> */
    private function state(SeoArticle $article): array
    {
        return json_decode((string) $article->articleMetas()->where('meta_key', self::META)->value('meta_value'), true) ?: [];
    }

    /** @param  array<string, mixed>  $state */
    private function save(SeoArticle $article, array $state): void
    {
        $article->articleMetas()->updateOrCreate(['meta_key' => self::META], ['meta_value' => (string) json_encode($state, JSON_UNESCAPED_UNICODE)]);
    }

    /** @return array{concept: array<string, string>, images: array<string, mixed>, summary: array<string, mixed>} */
    private function view(SeoArticle $article): array
    {
        $state = $this->state($article);
        $items = (array) ($state['items'] ?? []);

        return ['concept' => (array) ($state['concept'] ?? []), 'images' => array_values(array_replace(array_intersect_key(array_flip(self::SLOTS), $items), $items)), 'summary' => self::summary($items)];
    }

    private static function line(mixed $value, int $max): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags(is_scalar($value) ? (string) $value : '')) ?? ''), 0, $max);
    }
}
