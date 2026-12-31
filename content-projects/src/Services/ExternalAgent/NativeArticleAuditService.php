<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ExternalAgent;

use Closure;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Omnichannel\Addons\AiPrompt\Services\WorkflowParserService;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleContentFaqService;
use Omnichannel\Addons\Content\Services\ArticleFaqEditorService;
use Omnichannel\Addons\Content\Services\ArticleFaqResultNormalizer;
use Omnichannel\Addons\Content\Services\SeoArticleRevisionService;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\BusinessFacts\ArticleFactCheck;
use Omnichannel\Addons\Seo\Services\SeoAnalyzerService;
use Omnichannel\Addons\Seo\Services\SeoOverviewSettingsService;
use Omnichannel\Addons\Seo\Support\ArticleHtmlStructure;
use Omnichannel\Addons\Seo\Support\FaqHeadingMatcher;
use Omnichannel\Addons\Seo\Support\SeoScoringRulesRegistry as Rules;
use Omnichannel\Addons\WordPress\Services\WordPressArticleContentService;
use RuntimeException;

/**
 * Checks of a finished article for the Native Agent, and changes to single sections of it.
 *
 *   read  → what the official score finds, the sections of the article, which section has which problem and who can
 *           solve it. Nothing is judged again here: score and rules are those of SeoAnalyzerService.
 *   apply → only the given parts change. Every other byte of the article stays; the text before is kept in the version
 *           history; a section somebody changed in the meantime refuses the whole request.
 */
final class NativeArticleAuditService
{
    public const META = 'native_article_audit';

    /** A table helps where things are set side by side; without such a section none is asked for. */
    private const COMPARES = '/so sánh|phân loại|các loại|nhóm|tiêu chí|bảng|kích thước|thông số|chất liệu|khác nhau|ưu (?:và )?nhược|nên chọn|chọn .* nào|compare|versus|\bvs\b/iu';

    public function __construct(
        private readonly SeoAnalyzerService $analyzer,
        private readonly ArticleFactCheck $facts,
    ) {}

    /** @return array<string, mixed> */
    public function read(SeoProjectTask $task): array
    {
        $article = $this->article($task);
        [$html, $source] = $this->html($article);
        $sections = ArticleHtmlStructure::sections($html);
        $score = $this->analyzer->previewScoreContract($article, $html);
        $problems = $this->problems($task, $article, $sections, $score, $html);
        $blocked = $this->blocked($article, $source);

        return [
            'task_id' => (int) $task->id, 'article_id' => (int) $article->id, 'title' => (string) $article->title,
            'keyword' => (string) $this->analyzer->resolveFocusKeywordForArticle($article),
            'meta_description' => $this->analyzer->resolveMetaDescriptionForArticle($article),
            'document_version' => (int) ($article->document_version ?? 0),
            'score' => (int) $score['score'], 'score_version' => (string) $score['score_version'],
            'editable' => $blocked === null, 'blocked_reason' => $blocked,
            'problems' => $problems,
            'sections' => array_map(static fn (array $s): array => [
                'id' => ArticleHtmlStructure::sectionId($sections, $s['index']),
                'index' => $s['index'], 'kind' => $s['kind'], 'heading' => $s['heading'], 'hash' => self::hash($s['html']),
                'words' => count(ArticleHtmlStructure::words($s['html'])), 'has_image' => $s['has_image'], 'has_table' => $s['has_table'],
                'problems' => array_values(array_column(array_filter($problems, static fn (array $p): bool => $p['section'] === $s['index']), 'key')),
                'html' => $s['html'],
            ], $sections),
            'faq_count' => count($article->resolveFaqs()),
            'planned_links' => $this->plannedLinks($task),
            'last' => $this->last($article),
            'business_facts' => $this->facts->ref($article),
        ];
    }

    /**
     * @param  array<string, mixed>  $input  document_version, request_id, mode (fix | suggestion | faq), sections
     *   [{index, hash, html}], meta_description, faqs [{question, answer}], alts [{src, alt}]
     * @return array<string, mixed> what read() gives, for the new text
     */
    public function apply(SeoProjectTask $task, array $input, ?int $userId): array
    {
        $requestId = trim((string) ($input['request_id'] ?? ''));
        if (preg_match('/^[A-Za-z0-9._:-]{8,120}$/', $requestId) !== 1) {
            throw new InvalidArgumentException('request_id is required (8–120 chars, letters/digits/._:-).');
        }
        $mode = (string) ($input['mode'] ?? 'fix');
        if (! in_array($mode, ['fix', 'suggestion', 'faq'], true)) {
            throw new InvalidArgumentException('mode must be fix, suggestion or faq.');
        }
        $article = $this->article($task);

        return self::locked($article, function () use ($task, $article, $input, $requestId, $mode, $userId): array {
            if (($this->last($article)['request_id'] ?? null) === $requestId) {
                return ['replayed' => true] + $this->read($task);
            }
            $before = (int) $this->analyzer->previewScoreContract($article, (string) $article->body)['score'];
            $parts = $article->getConnection()->transaction(function () use ($task, $article, $input, $mode, $before, $userId, $requestId): array {
                $fresh = SeoArticle::query()->whereKey($article->id)->lockForUpdate()->firstOrFail();
                $blocked = $this->blocked($fresh, trim((string) $fresh->body) === '' ? 'none' : 'body');
                if ($blocked !== null) {
                    throw new RuntimeException('AUDIT_LOCKED: '.$blocked, 409);
                }
                if ((int) ($fresh->document_version ?? 0) !== (int) ($input['document_version'] ?? -1)) {
                    throw new RuntimeException('AUDIT_STALE: bài đã được sửa sau lần kiểm tra này. Kiểm tra lại rồi áp dụng.', 409);
                }
                app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->ensureCurrent($fresh, 'native_agent.audit');
                $parts = $this->change($task, $fresh, $input, $userId);
                if ($parts === []) {
                    throw new InvalidArgumentException('Không có thay đổi nào để lưu.');
                }
                $now = $fresh->fresh() ?? $fresh;
                $after = (int) $this->analyzer->previewScoreContract($now, (string) $now->body)['score'];
                if ($mode === 'fix' && $after < $before) {
                    throw new RuntimeException("AUDIT_NO_GAIN: bản sửa làm điểm giảm từ {$before} xuống {$after} nên không được lưu.", 409);
                }
                $now->articleMetas()->updateOrCreate(['meta_key' => self::META], ['meta_value' => (string) json_encode([
                    'request_id' => $requestId, 'mode' => $mode, 'parts' => $parts, 'before' => $before, 'after' => $after,
                    'actor_id' => $userId, 'at' => now()->toIso8601String(),
                ], JSON_UNESCAPED_UNICODE)]);

                return $parts;
            });
            $now = $article->fresh() ?? $article;
            app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->record($now, \Omnichannel\Addons\Content\Models\SeoArticleRelease::AI_AUDIT, $userId, [
                'channel' => 'native', 'request_id' => $requestId, 'mode' => $mode, 'parts' => $parts,
            ] + \Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::origin($input));
            $this->analyzer->analyzeSubmittedContent($now, (string) $now->body);
            $this->facts->refresh((int) $now->id);

            return ['replayed' => false, 'applied' => $parts, 'score_before' => $before] + $this->read($task->fresh() ?? $task);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<string> what changed
     */
    private function change(SeoProjectTask $task, SeoArticle $article, array $input, ?int $userId): array
    {
        $body = (string) $article->body;
        $sections = ArticleHtmlStructure::sections($body);
        $links = array_column($this->plannedLinks($task), 'url');
        $parts = [];
        $new = [];
        foreach (array_values((array) ($input['sections'] ?? [])) as $row) {
            $index = (int) (is_array($row) ? ($row['index'] ?? -1) : -1);
            $old = $sections[$index] ?? null;
            if ($old === null || self::hash($old['html']) !== (string) ($row['hash'] ?? '')) {
                throw new RuntimeException('AUDIT_STALE: phần này của bài đã thay đổi. Kiểm tra lại rồi áp dụng.', 409);
            }
            $html = trim((string) ($row['html'] ?? ''));
            $problem = self::sectionProblem($old, $html, $links);
            if ($problem !== null) {
                throw new InvalidArgumentException("SECTION_INVALID: phần {$index} — {$problem}.");
            }
            if ($html !== trim($old['html'])) {
                // The blank space between sections belongs to the article, not to the text.
                $tail = substr($old['html'], strlen(rtrim($old['html'])));
                $new[$index] = $html.$tail;
                $parts[] = 'section:'.$index;
            }
        }
        krsort($new);
        foreach ($new as $index => $html) {
            $body = substr_replace($body, $html, $sections[$index]['start'], $sections[$index]['length']);
        }
        foreach (array_values((array) ($input['alts'] ?? [])) as $row) {
            $with = is_array($row) ? $this->withAlt($body, (string) ($row['src'] ?? ''), (string) ($row['alt'] ?? '')) : $body;
            if ($with !== $body) {
                $body = $with;
                $parts[] = 'alt';
            }
        }
        $faqs = $this->faqs($article, $body, $input['faqs'] ?? null);
        if ($faqs !== []) {
            $body = app(ArticleContentFaqService::class)->materializePlannedFaqSlot($this->withFaqSlot($body));
        }
        $meta = $this->meta($task, $input['meta_description'] ?? null);

        if ($body !== (string) $article->body) {
            self::saveBody($article, $body, $userId, 'native_agent.audit');
        }
        if ($faqs !== []) {
            app(ArticleFaqEditorService::class)->saveFromEditor($article, $faqs);
            $article->unsetRelation('faqs');
            $parts[] = 'faq:'.count($faqs);
        }
        if ($meta !== null && $meta !== $this->analyzer->resolveMetaDescriptionForArticle($article)) {
            foreach (['seo_meta_description', 'meta_description'] as $key) {
                $article->articleMetas()->updateOrCreate(['meta_key' => $key], ['meta_value' => $meta]);
            }
            $parts[] = 'meta_description';
        }

        return array_values(array_unique($parts));
    }

    /**
     * What a new text of a section must not do to the article. Links and boxes that were there stay, nothing that
     * SEO-OPS does not know comes in.
     *
     * @param  array{kind: string, heading: string, html: string}  $old
     * @param  list<string>  $links  addresses the plan chose for the article
     */
    private static function sectionProblem(array $old, string $html, array $links): ?string
    {
        if ($html === '' || strlen($html) > 200000) {
            return 'nội dung trống hoặc quá dài';
        }
        preg_match_all('/<!--[\s\S]*?-->/u', $old['html'], $comments); // block marks that were there may stay
        if (($problem = ArticleHtmlStructure::fragmentProblem(str_replace($comments[0] ?? [], '', $html))) !== null) {
            return $problem;
        }
        $after = ArticleHtmlStructure::sections($html);
        if (count($after) !== 1 || ($after[0]['kind'] === 'intro') !== ($old['kind'] === 'intro') || $after[0]['heading'] !== $old['heading']) {
            return 'tiêu đề H2 của phần phải giữ nguyên và không thêm H2';
        }
        $pick = static function (string $pattern, string $text): array {
            preg_match_all($pattern, $text, $m);
            $found = array_map(static fn (string $v): string => html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $m[1] ?? []);
            sort($found);

            return $found;
        };
        $href = '/<a\b[^>]*\bhref\s*=\s*["\']([^"\']*)["\']/iu';
        if (array_diff($pick($href, $old['html']), $pick($href, $html)) !== []) {
            return 'thiếu liên kết đang có';
        }
        if (array_diff($pick($href, $html), $pick($href, $old['html']), $links) !== []) {
            return 'có liên kết mới không nằm trong kế hoạch';
        }
        foreach (['ảnh' => '/<img\b[^>]*\bsrc\s*=\s*["\']([^"\']*)["\']/iu', 'khối CTA' => '#(<div\b[^>]*\bseo-managed-cta\b[\s\S]*?</div\s*>)#iu', 'shortcode' => '/(\[\/?[a-z][a-z0-9_]*[^\]\r\n]*\])/iu'] as $name => $pattern) {
            if ($pick($pattern, $old['html']) !== $pick($pattern, $html)) {
                return "{$name} của phần phải giữ nguyên";
            }
        }

        return null;
    }

    /** @return list<array{question: string, answer: string}> */
    private function faqs(SeoArticle $article, string $body, mixed $value): array
    {
        if (! is_array($value) || $value === []) {
            return [];
        }
        if ($article->resolveFaqs() !== [] || $this->faqPairs($body) >= ArticleHtmlStructure::MIN_FAQ_PAIRS) {
            throw new RuntimeException('FAQ_EXISTS: bài đã có FAQ, không ghi đè.', 409);
        }
        $rows = app(ArticleFaqResultNormalizer::class)->normalize($value);
        if (count($rows) < 2 || count($rows) > 8) {
            throw new InvalidArgumentException('FAQ cần từ 2 đến 8 câu.');
        }
        foreach ($rows as $row) {
            if (mb_strlen($row['question']) > 250 || ArticleHtmlStructure::fragmentProblem($row['answer']) !== null || preg_match('/<(a|img|h[1-6]|table)\b/iu', $row['answer']) === 1) {
                throw new InvalidArgumentException('FAQ chỉ nhận câu hỏi ngắn và câu trả lời là văn bản thường.');
            }
        }

        return $rows;
    }

    /** The place of the FAQ: below its own heading, before the closing. */
    private function withFaqSlot(string $body): string
    {
        if (str_contains($body, WorkflowParserService::FAQ_SHORTCODE_PLACEHOLDER)) {
            return $body;
        }
        $slot = "<h2>Câu hỏi thường gặp</h2>\n<!-- omi:faq-slot -->\n";
        foreach (ArticleHtmlStructure::sections($body) as $s) {
            if ($s['kind'] === 'closing') {
                return substr_replace($body, $slot, $s['start'], 0);
            }
        }

        return rtrim($body)."\n".$slot;
    }

    private function meta(SeoProjectTask $task, mixed $value): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string) (is_scalar($value) ? $value : ''))) ?? '');
        if ($text === '') {
            return null;
        }
        if ($this->isRewrite($task)) {
            throw new RuntimeException('META_PROTECTED: Meta Description của bài viết lại thuộc trang đang chạy, chỉ sửa trên Web.', 409);
        }
        if (mb_strlen($text) < 50 || mb_strlen($text) > 200) {
            throw new InvalidArgumentException('Meta Description cần dài từ 50 đến 200 ký tự.');
        }

        return $text;
    }

    private function withAlt(string $body, string $src, string $alt): string
    {
        $alt = trim(preg_replace('/\s+/u', ' ', strip_tags($alt)) ?? '');
        if ($src === '' || $alt === '' || mb_strlen($alt) > 200) {
            return $body;
        }

        return preg_replace_callback('/<img\b[^>]*>/iu', static function (array $m) use ($src, $alt): string {
            $tag = $m[0];
            if (preg_match('/\bsrc\s*=\s*["\']([^"\']*)["\']/iu', $tag, $s) !== 1 || html_entity_decode($s[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $src
                || (preg_match('/\balt\s*=\s*["\']([^"\']*)["\']/iu', $tag, $a) === 1 && trim($a[1]) !== '')) {
                return $tag; // an alt text somebody wrote stays
            }
            $tag = preg_replace('/\s+alt\s*=\s*(["\'])[^"\']*\1/iu', '', $tag) ?? $tag;

            return '<img alt="'.htmlspecialchars($alt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"'.substr($tag, 4);
        }, $body) ?? $body;
    }

    /**
     * Rules the article fails, where, and who can solve it: ai (a part can be written again), image (a picture is
     * missing), suggest (a person decides), human (needs knowledge or a source the Agent does not have).
     *
     * @param  list<array<string, mixed>>  $sections
     * @param  array<string, mixed>  $score
     * @return list<array{key: string, points: int, message: string, fix: string, section: ?int, images?: list<array{src: string, near: string}>}>
     */
    private function problems(SeoProjectTask $task, SeoArticle $article, array $sections, array $score, string $html): array
    {
        $published = (int) ($article->wordpressLink?->wp_post_id ?? 0) > 0;
        $rows = [];
        foreach ((array) $score['rules'] as $rule) {
            if (! ($rule['failed'] ?? false)) {
                continue;
            }
            $key = (string) $rule['rule_id'];
            $row = ['key' => $key, 'points' => (int) $rule['deduction'], 'message' => (string) $rule['message'], 'fix' => 'human', 'section' => null];
            switch ($key) {
                case Rules::KEY_KEYWORD_MISSING_IN_INTRO:
                    $row = ['fix' => 'ai', 'section' => $sections[0]['index'] ?? null] + $row;
                    break;
                case Rules::KEY_KEYWORD_MISSING_IN_META:
                    $row = ['fix' => $this->isRewrite($task) ? 'human' : 'ai'] + $row;
                    break;
                case Rules::KEY_FAQ_MISSING:
                    $row = ['fix' => 'ai'] + $row;
                    break;
                case Rules::KEY_FEATURED_SNIPPET_MISSING:
                    $at = self::tableSection($sections);
                    $row = ['fix' => $at === null ? 'suggest' : 'ai', 'section' => $at] + $row;
                    break;
                case Rules::KEY_IMAGE_ALT_MISSING:
                    $row = ['fix' => 'ai', 'images' => self::withoutAlt($sections)] + $row;
                    break;
                case Rules::KEY_IMAGE_RATIO_MISSING:
                case Rules::KEY_IMAGE_RATIO_POOR:
                case Rules::KEY_IMAGE_RATIO_LOW:
                case Rules::KEY_IMAGE_RATIO_SUBOPTIMAL:
                    $row = ['fix' => 'image'] + $row;
                    break;
                case Rules::KEY_KEYWORD_MISSING_IN_TITLE:
                    $row = ['fix' => 'suggest'] + $row;
                    break;
                case Rules::KEY_KEYWORD_MISSING_IN_SLUG:
                    $row = ['fix' => $published ? 'human' : 'suggest'] + $row;
                    break;
            }
            $rows[] = $row;
        }

        return [...$rows, ...$this->factProblems($article, $html)];
    }

    /**
     * What the article says about the company against the confirmed facts of its website. No points and no gate: a clear
     * contradiction in the text can be corrected by the Agent, because the right value is known; the rest is for a person.
     *
     * @return list<array<string, mixed>>
     */
    private function factProblems(SeoArticle $article, string $html): array
    {
        if ($this->facts->ref($article) === null) {
            return [];
        }
        $rows = [];
        foreach ($this->facts->rows($article, $html) as $r) {
            if ($r['level'] === 'ok') {
                continue;
            }
            $where = $r['place'] === 'faq' ? 'FAQ' : ($r['heading'] !== '' ? $r['heading'] : 'Mở bài');
            $rows[] = [
                'key' => 'business_fact:'.substr(sha1($r['kind'].'|'.$r['value'].'|'.$r['quote']), 0, 10), 'points' => 0,
                'message' => "{$r['label']}: {$r['message']} Bài viết: “{$r['quote']}” ({$where}).".($r['approved'] !== null ? " Dữ kiện được duyệt: {$r['approved']}." : ''),
                'fix' => $r['level'] === 'red' && $r['place'] === 'body' ? 'ai' : 'human', 'section' => $r['section'], 'fact' => $r,
            ];
        }

        return array_slice($rows, 0, 20);
    }

    /** @param  list<array<string, mixed>>  $sections */
    private static function tableSection(array $sections): ?int
    {
        $best = null;
        $most = 0;
        foreach ($sections as $s) {
            if ($s['kind'] !== 'body' || $s['has_table']) {
                continue;
            }
            preg_match_all('/<h3\b[^>]*>([\s\S]*?)<\/h3\s*>/iu', $s['html'], $sub);
            $names = array_map(ArticleHtmlStructure::plainText(...), $sub[1] ?? []);
            $points = 2 * (preg_match(self::COMPARES, $s['heading']) === 1 ? 1 : 0) + count(array_filter($names, static fn (string $n): bool => preg_match(self::COMPARES, $n) === 1));
            if ($points > $most) {
                [$best, $most] = [$s['index'], $points];
            }
        }

        return $best;
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     * @return list<array{src: string, near: string}>
     */
    private static function withoutAlt(array $sections): array
    {
        $out = [];
        foreach ($sections as $s) {
            preg_match_all('/<img\b[^>]*>/iu', $s['html'], $m, PREG_OFFSET_CAPTURE);
            foreach ($m[0] ?? [] as [$tag, $at]) {
                if (preg_match('/\balt\s*=\s*["\']([^"\']*)["\']/iu', $tag, $a) === 1 && trim($a[1]) !== '') {
                    continue;
                }
                if (preg_match('/\bsrc\s*=\s*["\']([^"\']+)["\']/iu', $tag, $src) === 1) {
                    $out[] = ['src' => html_entity_decode($src[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'near' => trim($s['heading'].'. '.mb_substr(ArticleHtmlStructure::plainText(substr($s['html'], 0, $at)), -300))];
                }
            }
        }

        return array_slice($out, 0, 20);
    }

    private function faqPairs(string $html): int
    {
        return ArticleHtmlStructure::countFaqPairs($html, new FaqHeadingMatcher(app(SeoOverviewSettingsService::class)->getFaqCatchKeywords()));
    }

    /** @return array{0: string, 1: string} text and where it is from */
    private function html(SeoArticle $article): array
    {
        $body = trim((string) $article->body);
        if ($body !== '') {
            return [(string) $article->body, 'body'];
        }
        $read = app(WordPressArticleContentService::class)->resolveEditorHtmlDetailed($article);
        if (trim((string) ($read['html'] ?? '')) === '') {
            throw new RuntimeException('AUDIT_UNREADABLE: chưa đọc được nội dung bài'.(($read['source'] ?? '') === 'wp_fetch_failed' ? ' từ WordPress' : '').' nên không chấm điểm.', 409);
        }

        return [(string) $read['html'], (string) ($read['source'] ?? 'wordpress')];
    }

    private function blocked(SeoArticle $article, string $source): ?string
    {
        return match (true) {
            (string) ($article->review_status ?? '') === 'approved' => 'bài đã được duyệt, chỉ sửa trên Web',
            $source !== 'body' => 'nội dung bài chỉ có trên WordPress; mở bài trong trình soạn thảo một lần rồi kiểm tra lại',
            default => null,
        };
    }

    private function isRewrite(SeoProjectTask $task): bool
    {
        return in_array(SeoProjectTask::normalizeType((string) $task->type), SeoProjectTask::typesRequiringExistingArticle(), true);
    }

    /** @return list<array{url: string, anchor: string}> */
    private function plannedLinks(SeoProjectTask $task): array
    {
        return NativeManagerGenerationService::plannedLinks($task->embed_links);
    }

    /** @return array<string, mixed>|null */
    private function last(SeoArticle $article): ?array
    {
        return json_decode((string) $article->articleMetas()->where('meta_key', self::META)->value('meta_value'), true) ?: null;
    }

    private function article(SeoProjectTask $task): SeoArticle
    {
        $article = $task->article_id ? SeoArticle::query()->with(['articleMetas', 'wordpressLink', 'site'])->find((int) $task->article_id) : null;
        if (! $article instanceof SeoArticle) {
            throw new RuntimeException('ARTICLE_REQUIRED: bài chưa được viết.', 409);
        }

        return $article;
    }

    public static function hash(string $html): string
    {
        return substr(hash('sha256', $html), 0, 24);
    }

    /** New text of an article, with the one before it in the version history. Refused while somebody has it open. */
    public static function saveBody(SeoArticle $article, string $html, ?int $userId, string $origin): void
    {
        app(SeoArticleRevisionService::class)->ensureBaselineBeforeAiApply($article, (string) $article->body, (string) $article->title, ['origin' => $origin], $userId);
        app(ArticleContentFaqService::class)->persistArticleBodyHtml($article, $html);
    }

    /** One change at a time per article, for its text and its images. */
    public static function locked(SeoArticle $article, Closure $do): array
    {
        $lock = Cache::lock('native-article-write:'.$article->id, 180);
        if (! $lock->get()) {
            throw new RuntimeException('ARTICLE_BUSY: bài này đang được lưu.', 409);
        }
        try {
            return $do();
        } finally {
            $lock->release();
        }
    }
}
