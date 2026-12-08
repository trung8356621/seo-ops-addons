<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Routing\ConversationContextResolver;
use Omnichannel\Addons\AgentRuntime\Routing\ExecutionIntentDetector;
use Omnichannel\Addons\AgentRuntime\Routing\ImplicitSkillMap;
use Omnichannel\Addons\AgentRuntime\Routing\InputNormalizer;
use Omnichannel\Addons\AgentRuntime\Routing\LocalToolRoute;
use Omnichannel\Addons\AgentRuntime\Routing\SkillRetrievalV1;
use Omnichannel\Addons\AgentRuntime\Routing\ToolCardCatalog;
use Omnichannel\Addons\AgentRuntime\Routing\WeightedEvaluation;
use Omnichannel\Addons\AgentRuntime\Routing\WeightedRouteEvaluator;
use PHPUnit\Framework\TestCase;

/** Skill Retrieval V1: pure units (no Laravel, no Semantic Engine; the evaluator is scripted). */
final class AgentSkillRetrievalV1Test extends TestCase
{
    public function test_normalizer_folds_diacritics_and_expands_abbreviations(): void
    {
        $this->assertSame('tu khoa dang ky', InputNormalizer::fold('Từ Khóa Đăng Ký'));
        $normalizer = new InputNormalizer(['kw' => 'từ khóa', 'bv' => 'bài viết']);
        $this->assertSame('các từ khóa của bài viết này', $normalizer->normalize('Các  KW của BV này'));
    }

    public function test_catalog_covers_all_30_tools_with_valid_bindings(): void
    {
        $catalog = ToolCardCatalog::load();
        $this->assertCount(30, array_filter($catalog->tools(), static fn (array $t): bool => ($t['reject'] ?? false) !== true));
        $executes = array_keys(array_filter($catalog->tools(), static fn (array $t): bool => $t['family'] === 'EXECUTE'));
        sort($executes);
        $this->assertSame(['seo_audit.draft_action', 'seo_audit.publish'], $executes);
        foreach ($catalog->groups() as $group) {
            $this->assertLessThanOrEqual(12, count($group['examples']));
        }
    }

    public function test_simulated_tools_are_never_executable(): void
    {
        $catalog = ToolCardCatalog::load()->withSimulated(['sim.backlink_audit' => ['skill' => 'simulated', 'module' => 'sim', 'cards_en' => ['audit backlinks']]]);
        $tool = $catalog->tool('sim.backlink_audit');
        $this->assertTrue($tool['simulated']);
        $this->assertNull($tool['capability']);
        $this->assertSame('READ', $tool['family']);
    }

    public function test_execution_detector_separates_commands_from_questions(): void
    {
        $detector = ExecutionIntentDetector::fromCatalog(ToolCardCatalog::load());
        $this->assertTrue($detector->isExecution('Đăng bài balo du lịch lên WordPress'));
        $this->assertTrue($detector->isExecution('giúp mình xóa các từ khóa trùng'));
        $this->assertTrue($detector->isExecution('please publish the travel backpack article'));
        $this->assertFalse($detector->isExecution('Bài balo du lịch đã đủ điều kiện đăng chưa'));
        $this->assertFalse($detector->isExecution('Có bao nhiêu bài cần sửa?'));
        $this->assertFalse($detector->isExecution('which articles should I fix first'));
        // Folding must not turn "đang" (currently) into "đăng" (publish).
        $this->assertFalse($detector->isExecution('kw đang theo dõi'));
        $this->assertFalse($detector->isExecution('kw dang theo doi'));
        $this->assertFalse($detector->isExecution('CP dang mo'));
        $this->assertTrue($detector->isExecution('dang bai balo du lich len wordpress'));
        $this->assertTrue($detector->isExecution('dua 10 bai diem thap vao draft giup'));
    }

    public function test_switch_marker_routes_the_message_on_its_own(): void
    {
        $evaluator = new ScriptedEvaluator([
            'giờ xem hiệu suất search console tuần này' => ['gsc.performance' => 0.6],
            'top từ khóa theo volume' => ['keywords.inventory' => 0.81],
        ]);
        $engine = new SkillRetrievalV1($evaluator, ToolCardCatalog::load());
        $history = [['role' => 'user', 'content' => 'top từ khóa theo volume'], ['role' => 'assistant', 'content' => '...']];
        $decision = $engine->decide('Giờ xem hiệu suất GSC tuần này', $history, static fn (string $m): ?LocalToolRoute => null);
        $this->assertSame('gsc.performance', $decision['tool']);
        $this->assertSame('standalone_switch', $decision['context']['mode']);
    }

    public function test_reject_class_wins_means_out_of_scope(): void
    {
        $evaluator = new ScriptedEvaluator(['thời tiết ngày mai' => ['oos.general' => 0.9, 'gsc.performance' => 0.6]]);
        $engine = new SkillRetrievalV1($evaluator, ToolCardCatalog::load());
        $this->assertSame('none', $engine->decide('thời tiết ngày mai', [], static fn (string $m): ?LocalToolRoute => null)['kind']);
    }

    public function test_context_resolver_uses_last_user_turn_only(): void
    {
        $resolver = ConversationContextResolver::fromCatalog(ToolCardCatalog::load());
        $previous = $resolver->previousTurn([
            ['role' => 'user', 'content' => 'top từ khóa'],
            ['role' => 'assistant', 'content' => 'Đây là danh sách bài viết...'],
        ]);
        $this->assertSame('top từ khóa', $previous['previous_user']);
        $this->assertSame([], $previous['earlier']);
        $this->assertNull($resolver->previousTurn([['role' => 'assistant', 'content' => 'xin chào']]));
        $this->assertTrue($resolver->isShort('còn trang sau?'));
    }

    public function test_follow_up_inherits_previous_skill_and_strong_message_switches(): void
    {
        $evaluator = new ScriptedEvaluator([
            // standalone "còn nữa không": weak, wrong skill
            'con nua khong' => ['articles.inventory' => 0.55],
            // previous turn
            'top từ khóa theo volume' => ['keywords.inventory' => 0.81, 'articles.inventory' => 0.6],
            // inherited query, restricted to keyword-intelligence
            'top từ khóa theo volume con nua khong' => ['keywords.inventory' => 0.7, 'articles.inventory' => 0.66],
            // a new, confident question switches skill
            'hiệu suất search console tuần này' => ['gsc.performance' => 0.86], // 'gsc' expanded by the lexicon
        ]);
        $engine = new SkillRetrievalV1($evaluator, ToolCardCatalog::load());
        $none = static fn (string $m): ?LocalToolRoute => null;
        $history = [['role' => 'user', 'content' => 'top từ khóa theo volume'], ['role' => 'assistant', 'content' => '...']];

        $follow = $engine->decide('con nua khong', $history, $none);
        $this->assertSame('keywords.inventory', $follow['tool']);
        $this->assertSame('followup_inherit', $follow['context']['mode']);

        $switch = $engine->decide('hiệu suất gsc tuần này', $history, $none);
        $this->assertSame('gsc.performance', $switch['tool']);
        $this->assertSame('standalone_strong', $switch['context']['mode']);
    }

    public function test_execution_request_never_routes_to_a_read_tool(): void
    {
        $evaluator = new ScriptedEvaluator(['xóa các từ khóa trùng' => ['keywords.inventory' => 0.8, 'seo_audit.draft_action' => 0.4]]);
        $engine = new SkillRetrievalV1($evaluator, ToolCardCatalog::load());
        $decision = $engine->decide('xóa các từ khóa trùng', [], static fn (string $m): ?LocalToolRoute => null);
        $this->assertSame('execution_unsupported', $decision['kind']);
        $this->assertSame('keyword-intelligence', $decision['skill']);
    }

    public function test_analytical_question_skips_business_fact_tables(): void
    {
        $evaluator = new ScriptedEvaluator(['vì sao cụm từ khóa này yếu' => ['biz.keyword.clusters' => 0.8, 'keywords.landscape' => 0.7]]);
        $engine = new SkillRetrievalV1($evaluator, ToolCardCatalog::load());
        $decision = $engine->decide('vì sao cụm từ khóa này yếu', [], static fn (string $m): ?LocalToolRoute => null);
        $this->assertSame('keywords.landscape', $decision['tool']);
    }

    public function test_insufficient_article_coverage_is_a_read_across_paraphrases_not_a_mutation(): void
    {
        $engine = new SkillRetrievalV1(new ScriptedEvaluator([]), ToolCardCatalog::load());
        $none = static fn (string $m): ?LocalToolRoute => null;
        foreach ([
            'Nhóm nào chưa có đủ bài viết?',
            'Chủ đề nào còn thiếu nội dung?',
            'Which topic groups do not have enough articles?',
            'Topics nào đang thiếu content?',
            'Content area nào needs more bài viết?',
        ] as $question) {
            $decision = $engine->decide($question, [], $none);
            self::assertSame('keywords.landscape', $decision['tool'], $question);
            self::assertTrue($decision['coverage_read'], $question);
        }
        self::assertNotSame('keywords.landscape', $engine->decide('Xóa nhóm chưa có đủ bài viết', [], $none)['tool'] ?? null);
    }

    public function test_below_min_score_is_out_of_scope(): void
    {
        $evaluator = new ScriptedEvaluator(['thời tiết hôm nay' => ['articles.inventory' => 0.21]]);
        $engine = new SkillRetrievalV1($evaluator, ToolCardCatalog::load());
        $this->assertSame('none', $engine->decide('thời tiết hôm nay', [], static fn (string $m): ?LocalToolRoute => null)['kind']);
    }

    public function test_implicit_skill_map_prefers_capability_over_module(): void
    {
        $route = static fn (?string $capability, ?string $module): LocalToolRoute => new LocalToolRoute('confident', $capability, 1.0, true, [], 'test', 'READ', $module);
        $this->assertSame('work-history', ImplicitSkillMap::forRoute($route('work.stats', 'content_projects'))['id']);
        $this->assertSame('seo-audit', ImplicitSkillMap::forRoute($route('seo_audit.improve', 'articles'))['id']);
        $this->assertSame('internal-linking', ImplicitSkillMap::forRoute($route('biz.link.orphans', 'internal_links'))['id']);
        $this->assertSame('content-inventory', ImplicitSkillMap::forRoute($route('articles.inventory', 'articles'))['id']);
        $this->assertSame('internal-linking', ImplicitSkillMap::forRoute($route(null, 'internal_links'))['id']);
        $this->assertNull(ImplicitSkillMap::forRoute($route(null, null)));
    }
}

/** Returns the scripted relevance for a query, restricted to the tools present in the groups. */
final class ScriptedEvaluator implements WeightedRouteEvaluator
{
    /** @param array<string, array<string, float>> $script */
    public function __construct(private readonly array $script) {}

    public function evaluate(string $query, array $groups): WeightedEvaluation
    {
        $refs = [];
        foreach ($groups as $group) {
            $refs[$group['targets'][0]['ref']] = true;
        }
        $candidates = [];
        foreach ($this->script[$query] ?? [] as $ref => $score) {
            if (isset($refs[$ref])) {
                $candidates[] = ['ref' => $ref, 'semantic_relevance' => $score, 'weight' => 100.0, 'score' => $score, 'group_id' => 'g', 'example' => ''];
            }
        }

        return new WeightedEvaluation($candidates === [] ? 'none' : 'confident', $candidates[0]['ref'] ?? null, $candidates);
    }
}
