<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\AiPrompt\Services\ArticleOutlineVocabularySplitExecutor;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectRewriteKeywordCanonicalizer;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectItemIdentity;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectTaskCanonicalInputBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Outline/Vocabulary receive the subject only through {{input}}. Golden cases are the production
 * variables observed by the 30/11/2026 guarded dry compile (articles #4308, #2697, #4446, #14311).
 */
final class ContentProjectSubjectPreservationTest extends TestCase
{
    /**
     * @return iterable<string, array{string, array<string, string>, string}>
     */
    public static function goldenCases(): iterable
    {
        yield '#4308 rewrite: TOP 8 intent beyond keyword' => [
            SeoProjectTask::TYPE_REWRITE,
            [
                'post_title' => 'TOP 8 Balo dành cho dân đi phượt, du lịch chống nước tốt nhất',
                'focus_keyword' => 'Balo dành cho dân đi phượt',
                'topic' => 'TOP 8 Balo dành cho dân đi phượt, du lịch chống nước tốt nhất',
                'rewrite_notes' => 'Rewrite: Chưa gán từ khóa chính cho bài viết..',
            ],
            "Tiêu đề bài hiện có: TOP 8 Balo dành cho dân đi phượt, du lịch chống nước tốt nhất\nTừ khóa chính: Balo dành cho dân đi phượt",
        ];
        yield '#2697 rewrite: model entity only in title' => [
            SeoProjectTask::TYPE_REWRITE,
            [
                'post_title' => 'May Túi đựng mỹ phẩm Dưa Hấu Đỏ',
                'focus_keyword' => 'túi đựng mỹ phẩm Hợp Phát',
                'rewrite_notes' => 'Rewrite: Cần ít nhất 2 thẻ H2 trong bài viết., Thiếu khoảng :missing từ.',
            ],
            "Tiêu đề bài hiện có: May Túi đựng mỹ phẩm Dưa Hấu Đỏ\nTừ khóa chính: túi đựng mỹ phẩm Hợp Phát",
        ];
        yield '#4446 rewrite: title equals keyword (no duplicate line)' => [
            SeoProjectTask::TYPE_REWRITE,
            [
                'post_title' => 'May gia công balo túi xách quà tặng hội thảo ở đâu chất lượng',
                'focus_keyword' => 'May gia công balo túi xách quà tặng hội thảo ở đâu chất lượng',
            ],
            'Từ khóa chính: May gia công balo túi xách quà tặng hội thảo ở đâu chất lượng',
        ];
        yield '#14311 create: unchanged' => [
            SeoProjectTask::TYPE_CREATE,
            [
                'post_title' => 'Vật liệu tái chế trong thời trang',
                'focus_keyword' => 'Vật liệu tái chế trong thời trang',
                'topic' => 'Vật liệu tái chế trong thời trang',
            ],
            "Ý tưởng: Vật liệu tái chế trong thời trang\nTừ khóa chính: Vật liệu tái chế trong thời trang",
        ];
    }

    /**
     * @param  array<string, string>  $variables
     */
    #[DataProvider('goldenCases')]
    public function test_golden_canonical_input(string $type, array $variables, string $expected): void
    {
        $stamped = ContentProjectTaskCanonicalInputBuilder::stamp($variables, $type);

        self::assertSame($expected, $stamped['input']);
    }

    /**
     * Subject preservation: Outline and Vocabulary {{input}} contain the title (when it differs from the
     * keyword) and the focus keyword; audit-generated notes never leak in.
     *
     * @param  array<string, string>  $variables
     */
    #[DataProvider('goldenCases')]
    public function test_outline_and_vocabulary_input_preserve_subject(string $type, array $variables, string $_expected): void
    {
        $stamped = ContentProjectTaskCanonicalInputBuilder::stamp($variables, $type);
        $split = (new \ReflectionClass(ArticleOutlineVocabularySplitExecutor::class))->newInstanceWithoutConstructor();
        $vocabulary = $split->bindVocabularyVariables($stamped, [], '(outline from step 1)');

        $title = ContentProjectItemIdentity::normalize($variables['post_title']);
        $keyword = ContentProjectItemIdentity::normalize($variables['focus_keyword']);
        foreach (['outline' => $stamped['input'], 'vocabulary' => $vocabulary['input']] as $step => $input) {
            self::assertStringContainsString($title, $input, $step.' lost the title');
            self::assertStringContainsString($keyword, $input, $step.' lost the focus keyword');
            self::assertStringNotContainsString('Rewrite:', $input, $step.' leaked audit notes');
        }
    }

    public function test_rewrite_input_falls_back_to_title_without_keyword(): void
    {
        self::assertSame(
            'Old Title',
            ContentProjectTaskCanonicalInputBuilder::forRewrite(['post_title' => 'Old Title']),
        );
    }

    public function test_title_comparison_is_case_insensitive(): void
    {
        self::assertSame(
            'Từ khóa chính: balo du lịch',
            ContentProjectTaskCanonicalInputBuilder::forRewrite([
                'post_title' => 'Balo Du Lịch',
                'focus_keyword' => 'balo du lịch',
            ]),
        );
    }

    public function test_canonicalizer_persists_the_shared_side_effect_free_target(): void
    {
        $canonicalizer = (string) file_get_contents(
            (string) (new \ReflectionClass(ContentProjectRewriteKeywordCanonicalizer::class))->getFileName(),
        );
        $canonicalize = substr($canonicalizer, (int) strpos($canonicalizer, 'public function canonicalize'), 1200);
        self::assertStringContainsString('$this->selectTarget(', $canonicalize);
        self::assertSame(1, substr_count($canonicalizer, 'preparePhraseForStorage'));
    }
}
