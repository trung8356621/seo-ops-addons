<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRegistry;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * V0.4 WP1 — read vs decision routing. Decision questions must reach Native Agent reasoning
 * (isAnalytical → presentation "reason", no deterministic capability match); plain reads stay direct.
 * Cases: Plan Semantic Investigation Q1–Q4 + owner examples (V0.4 brief §3).
 */
final class AgentDecisionIntentRoutingTest extends TestCase
{
    #[Test]
    public function decision_questions_are_analytical(): void
    {
        foreach ([
            'Website này nên cải thiện SEO tổng thể như thế nào?',          // Q1
            'Những từ khóa lệch chủ đề nào nên loại khỏi danh sách cân nhắc?', // Q2
            'Những bài viết hiện có nào đáng được viết lại?',               // Q3
            'Which keywords should be excluded?',
            'Which articles deserve rewriting?',
            'How should this website improve SEO?',
            'Có nên giữ các bài thời trang không?',
            'Từ khóa thời trang giữ hay loại?',
            'Topic yếu nào cần xử lý trước?',
            'Những từ khóa nào nên loại bỏ?',
        ] as $q) {
            self::assertTrue(BusinessCapabilityRegistry::isAnalytical($q), $q);
            self::assertNull(BusinessCapabilityRegistry::match($q), 'no deterministic read for: '.$q);
        }
    }

    #[Test]
    public function plain_reads_are_not_analytical(): void
    {
        foreach ([
            'Có bao nhiêu từ khóa chưa thuộc nhóm?',
            'How many keywords are unassigned?',
            'How many keywords have no topic?',
            'List articles with low SEO scores.',
            'Bài nào có điểm SEO thấp?',
            'Liệt kê 25 từ khóa đầu tiên',
            'Link Pool đang có bao nhiêu mục chờ?',
            'Tóm tắt các nhóm keyword hiện có',
        ] as $q) {
            self::assertFalse(BusinessCapabilityRegistry::isAnalytical($q), $q);
        }
    }

    #[Test]
    public function existing_capability_reads_still_match(): void
    {
        self::assertSame('biz.keyword.clusters', BusinessCapabilityRegistry::match('Có bao nhiêu từ khóa chưa thuộc nhóm?')?->key);
        self::assertSame('biz.keyword.quality', BusinessCapabilityRegistry::match('Keyword nào kém chất lượng?')?->key);
    }
}
